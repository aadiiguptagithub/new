# Atelier BOQ — Mobile Call Log Sync API (`v1`)

> Backend contract for the Android app. All endpoints live on the **Workspace host** (e.g. `https://app.example.com` or `https://<host>/app` in `SINGLE_HOST` mode) and include `X-API-Version: 1`, `Cache-Control: no-store, private`, and `X-Content-Type-Options: nosniff`.

## Security & Authentication Model

1. **Token issuance is WebView-only (session + CSRF):** The Android app obtains a device token by calling `POST /api/v1/mobile/device-token` from the authenticated Workspace WebView session (with cookie `atelier_workspace_session` and header `X-CSRF-TOKEN`).
2. **Strict token scope:** Issued tokens are Laravel Sanctum bearer tokens with ability **`mobile:call-log`** only. They are bound to `user_id + tenant_id + device_id + security_version` and **expire in 90 days**. They cannot access any non-mobile `/api/v1/*` CRM endpoint.
3. **Normal web logout does NOT revoke device tokens:** Logging out on a PC does not stop background phone call sync. Call `POST /api/v1/mobile/device-token/revoke` when the user logs out inside the Android app. Users (and Owners/Managers for the workspace) can also revoke any device at `GET /settings/mobile-devices`.
4. **Password change / reset / session revocation invalidates tokens immediately:** `ResetAccountPassword` calls `RevokeSessions`, which increments `users.security_version`. Every mobile token request verifies `user.security_version === token.security_version`.
5. **Per-request checks on every bearer request:**
   - Token exists, is not expired, and has ability `mobile:call-log`
   - User exists and `status = 'active'`
   - `user.security_version === token.security_version`
   - Membership exists and `status = 'active'` in `token.tenant_id`
   - Tenant exists and `status = 'active'`
   - Active subscription allows access and plan includes `mobile_app = true`

---

## Endpoints

### 1. Issue Mobile Device Token
`POST /api/v1/mobile/device-token`

**Auth:** Workspace session cookie + CSRF token (`X-CSRF-TOKEN`).
**Rate limit:** `crm-write` (40/min per user).

**Request Body (`application/json`):**
```json
{
  "device_id": "android-9f2c8b1d-4e7a-4b22-a3e1-112233445566",
  "device_name": "Pixel 8 (Sales SIM)"
}
```
| Field | Rules |
| --- | --- |
| `device_id` | required, string, min 4, max 100. Stable ID for this device install. |
| `device_name` | optional, string, max 120. Display name shown on `/settings/mobile-devices`. |
| `tenant_id` | prohibited (always derived from active workspace session). |

*Re-issuing for the same `(user_id, tenant_id, device_id)` replaces the previous token for that device.*

**Response `201 Created`:**
```json
{
  "token": "1|[HIDDEN_SANCTUM_TOKEN]",
  "token_id": 1,
  "token_type": "Bearer",
  "abilities": ["mobile:call-log"],
  "device_id": "android-9f2c8b1d-4e7a-4b22-a3e1-112233445566",
  "device_name": "Pixel 8 (Sales SIM)",
  "tenant": "01JXYZTENANTPUBLICID00000",
  "expires_at": "2027-03-30T15:30:00+00:00"
}
```

---

### 2. Revoke Current Device Token (App Logout)
`POST /api/v1/mobile/device-token/revoke`

**Auth:** `Authorization: Bearer <token>` (no session cookie / CSRF).
**Rate limit:** `mobile-sync` (30/min per user + device).

**Response `200 OK`:**
```json
{
  "revoked": true
}
```

---

### 3. Sync Call Logs Batch
`POST /api/v1/mobile/call-logs/sync`

**Auth:** `Authorization: Bearer <token>` (no session cookie / CSRF).
**Rate limit:** `mobile-sync` (30/min per user + device).
**Max body size:** 1 MiB. **Max batch size:** 100 calls.

**Recommended `device_call_key` formula on Android:**
Derive deterministically from `normalized_phone + "|" + started_at_utc_epoch_sec + "|" + direction` (e.g. SHA-256 hex). Because idempotency is enforced uniquely on **`(tenant_id, user_id, device_call_key)`**, reinstalling the app will not create duplicate rows.

**Privacy & Matching Rules:**
- Do **not** send `contact_name` or `raw_meta` — both fields are **prohibited** (`422`).
- Phone numbers are normalized with `App\Support\PhoneDigits::key()` (strips formatting, Indian-script digits, `00`, leading `0`, `91`, `091`).
- Matched within the token's tenant against `leads.phone_normalized` and `leads.alternate_phones` (alternate lookup built once per batch).
- **0 matches (unmatched):** **NOT stored.**
- **1 match:** Stored with `lead_id` set, `match_status = 'matched'`.
- **>1 matches (ambiguous):** Stored with `lead_id = null`, `match_status = 'ambiguous'`.
- **Uniform response (no lead leakage):** Every valid call returns `"status": "accepted"` regardless of whether it was matched, ambiguous, duplicate, unmatched, or belongs to a lead the sales user cannot view. No lead IDs, names, or match counts are returned.

**Request Body (`application/json`):**
```json
{
  "calls": [
    {
      "device_call_key": "a7f3c91d4b82e056f123456789abcdef",
      "phone": "+91 98765 43210",
      "direction": "outgoing",
      "duration_sec": 145,
      "started_at": "2026-12-30T10:15:30Z",
      "sim_slot": 0
    },
    {
      "device_call_key": "b8e4d02e5c93f1670123456789abcdef",
      "phone": "09811122233",
      "direction": "missed",
      "duration_sec": 0,
      "started_at": "2026-12-30T11:02:00Z"
    }
  ]
}
```
| Field | Rules |
| --- | --- |
| `calls` | required, array, min 1, max 100 |
| `calls.*.device_call_key` | required, string, min 1, max 128 |
| `calls.*.phone` | required, string, min 3, max 32 |
| `calls.*.direction` | required, one of: `incoming`, `outgoing`, `missed`, `rejected`, `unknown` |
| `calls.*.duration_sec` | required, integer, min 0, max 86400 |
| `calls.*.started_at` | required, valid date string (ISO-8601 UTC recommended) |
| `calls.*.sim_slot` | optional, integer, `0`–`3` |
| `calls.*.contact_name` | **prohibited** (`422`) |
| `calls.*.raw_meta` | **prohibited** (`422`) |
| `tenant_id` | **prohibited** (`422`) |

**Response `200 OK`:**
```json
{
  "results": [
    {
      "device_call_key": "a7f3c91d4b82e056f123456789abcdef",
      "status": "accepted"
    },
    {
      "device_call_key": "b8e4d02e5c93f1670123456789abcdef",
      "status": "accepted"
    }
  ]
}
```

---

### 4. Web UI Device Management (Session + CSRF)
- `GET /settings/mobile-devices` — Lists connected devices (own devices for normal members; all workspace devices for `owner`/`manager`).
- `DELETE /settings/mobile-devices/{token}` — Revokes a specific device token.

---

## Error Codes

| HTTP Status | `code` | Meaning |
| --- | --- | --- |
| `401` | `UNAUTHENTICATED` | Missing bearer token or missing workspace session. |
| `401` | `TOKEN_REVOKED` | Token invalid, deleted, or invalidated by `security_version` change (password reset / session revoke). |
| `401` | `TOKEN_EXPIRED` | Token exceeded its 90-day expiry. |
| `401` | `ACCOUNT_INACTIVE` | User account is suspended/inactive. |
| `403` | `FORBIDDEN` | Token lacks `mobile:call-log` ability. |
| `403` | `TENANT_INACTIVE` | Workspace tenant is suspended/inactive. |
| `403` | `MEMBERSHIP_INACTIVE` | User's membership in the tenant is inactive/removed. |
| `403` | `SUBSCRIPTION_INACTIVE` | Subscription expired, suspended, or missing. |
| `403` | `MOBILE_APP_NOT_IN_PLAN` | Current plan version has `mobile_app = false`. |
| `413` | `PAYLOAD_TOO_LARGE` | Request body exceeds 1 MiB. |
| `419` | `CSRF_MISMATCH` | Missing/invalid CSRF token on `POST /api/v1/mobile/device-token`. |
| `422` | `VALIDATION_FAILED` | Invalid fields, >100 calls, or prohibited field (`contact_name`, `raw_meta`, `tenant_id`). |
| `429` | `RATE_LIMITED` | Exceeded 30 req/min (`mobile-sync`) or 40 req/min (`crm-write`). |
