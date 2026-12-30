# Load test, speed fixes aur VPS setup

29 December 2026

## 1. Seedha jawab

| Kitni companies | Server | Kyun |
|---|---|---|
| **Shuruaat, ~100 tak** | **1 VPS: 4 vCPU, 16 GB RAM, 200 GB NVMe** | Aaram se chalega, peak par bhi jagah bachegi |
| 100 se ~250 | 1 VPS: 8 vCPU, 32 GB RAM, 400 GB NVMe | Wahi setup, bada plan |
| 250 se ~500 | 2 server: app 8 vCPU / 16 GB, database 8 vCPU / 32 GB | Database ko apna server chahiye |
| **1000 companies × 100 lead roz × 7 log** | **2 server: app 16 vCPU / 32 GB, database 16 vCPU / 64 GB / 1 TB NVMe, dono "dedicated CPU"** | Shared CPU is load par bharosemand nahi |

Pehle din 1000 company wala server mat lijiye. 4 vCPU se shuru kijiye aur section 6 ke nishaan dekh kar badhaiye.

## 2. Test kaise hua

- Laptop par **alag test database**: 1000 companies, 7000 account (har company mein 7 role), 2.4 lakh lead, 10 lakh activity. Aapka asli database chhua nahi gaya.
- Teen size ki company: 100 lead (nayi), 3,200 lead (1 mahina), 36,700 lead (1 saal, roz 100 ke hisaab se).
- Laptop chhota hai (2 core), isliye 1000 company ki poori bheed ek saath nahi chali. Har request ka CPU aur database kharcha naapa, aur usse VPS ka size nikala.

**Peak ghante ka andaza (maana hua, naapa hua nahi):** 7000 mein se 4200 log app khola rakhe, 2100 kaam kar rahe. Isse kareeb 185 request/second aur 5 naye lead/second bante hain.

## 3. Nateeja: pehle aur ab

Ek saal purani company (36,700 lead), Owner, ek-ek page:

| Page | Pehle | Ab |
|---|---|---|
| Dashboard | 7.0 s | **0.5 s** |
| Leads list | 5.1 s | **0.5 s** |
| Worked leads | 6.2 s | **0.5 s** |
| Activity log | 3.9 s | **0.24 s** |
| Quotations | 2.0 s | **0.11 s** |
| Leads search | 1.8 s | **0.8 s** |
| Site visits | 0.95 s | **0.26 s** |
| Lead page | 0.75 s | **0.3 s** (search se aane par 0.7 s) |
| Leads list ki har 15 second wali jaanch | 0.69 s | **0.04 s** |
| Reports | 0.7 s | 0.6 s |

Bheed (4 log lagataar, laptop par):

| | Pehle | Ab |
|---|---|---|
| 1 saal purani company | 3.1 request/s | **12 request/s** |
| Nayi company | 16–19 request/s | 19–21 request/s |
| Error | 0 | 0 |

Website form se lead: laptop par bhi **15 lead/second**, 542 mein se 542 save. Roz 1 lakh lead ka average sirf 1.2 lead/second hai.

## 4. Issue list

### Theek ho gaye

| # | Kahan | Dikkat | Kya kiya |
|---|---|---|---|
| 1 | Leads list, dashboard, worked leads | Ek page ke 25 lead ke liye company ke saare lead padhe jaate the | Pehle sirf us page ke number, phir unki detail |
| 2 | Upar ki ginti (overdue, callback) | Har lead ke liye alag se follow-up dekha jaata tha | Poori company ke liye ek baar |
| 3 | **Naya lead aane par duplicate jaanch** | Saare lead padhta **aur lock karta** tha: 0.4 s, us dauraan baaki log atakte | Phone aur email index se: 0.013 s |
| 4 | Lead page ke aage/peeche button | Search ke baad wahi search do baar | Ek baar |
| 5 | Leads list ki 15 second wali jaanch | Saare lead ginta tha | Sirf sabse naya badlaav dekhta hai |
| 6 | Quotations, site visit ke dropdown | Saare lead sort hote the | Sirf zaroori lead |
| 7 | Meta lead laana | Ek ke baad ek company, 1000 par 10+ minute lagte | `META_SYNC_RUNNERS` se kai saath |
| 8 | Database | 5 index kam the | Naya migration `2026_12_29_000003` |

Jaanch: purane aur naye code ke **329 page** milaye (4 size ki company, 7 role). Sab ek jaise, 0 farak. MySQL aur MariaDB dono par test pass.

### Server par karna hai (code ka kaam nahi)

| # | Dikkat | Upay |
|---|---|---|
| 9 | Abhi cron har minute sirf ~20 background kaam karta hai (Meta lead, email, PDF, WhatsApp). Zyada company par line lambi hoti jayegi | Hamesha chalne wale worker (section 5) |
| 10 | App ka apna backup 125 second mein ruk jaata hai, bade database par poora nahi hoga | Roz `mysqldump` + VPS snapshot |
| 11 | Data: 1000 company par kareeb 180–290 GB/saal. 100 company par 18–29 GB/saal | Disk dekhte rahiye, 1 saal baad purana data archive |

### Baad mein dekhna hai

| # | Kya | Kab |
|---|---|---|
| 12 | Bell har minute 30 chhoti query karti hai, kul request ka ~38% | 500+ company par. Sabse aasan: 60 ki jagah 90 second |
| 13 | Search lead ki poori detail mein dhoondhta hai, 36,000 lead par 0.7 s | Jab kisi company ke 1 lakh+ lead hon |
| 14 | Starter aur Pro plan mein 2 seat hain, 7 log ke liye extra seat chahiye | Yeh pricing ka faisla hai |

## 5. VPS setup (4 vCPU / 16 GB)

Ubuntu 24.04, Nginx, PHP 8.4 FPM, MySQL 8.4. Data center India (Mumbai) rakhiye.

**App ka `.env`** (badalne ke baad `php artisan optimize`)

```ini
APP_ENV=production
APP_DEBUG=false
QUEUE_CONNECTION=database
QUEUE_SCHEDULED_WORKER=false
QUEUE_WEB_PUMP=false
DB_QUEUE_RETRY_AFTER=150
META_SYNC_RUNNERS=2
```

`QUEUE_SCHEDULED_WORKER=false` tabhi rakhiye jab neeche wale worker chal rahe hon, warna email aur PDF ruk jayenge.

**PHP-FPM**

```ini
pm = static
pm.max_children = 20
pm.max_requests = 1000
```

**OPcache** (har deploy ke baad `systemctl reload php8.4-fpm`)

```ini
opcache.enable = 1
opcache.memory_consumption = 256
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 0
```

**MySQL**

```ini
innodb_buffer_pool_size = 6G
innodb_redo_log_capacity = 2G
innodb_flush_log_at_trx_commit = 1
max_connections = 150
slow_query_log = ON
long_query_time = 0.5
```

**Cron** (ek hi line)

```
* * * * * cd /var/www/atelier/private-app && php artisan schedule:run >> /dev/null 2>&1
```

**Supervisor** (hamesha chalne wale worker)

```ini
[program:atelier-fast]
command=php /var/www/atelier/private-app/artisan queue:work database --queue=integrations,notifications,mail,whatsapp,default,foundation,campaigns --sleep=1 --tries=3 --max-time=3600
numprocs=3
process_name=%(program_name)s_%(process_num)02d
user=www-data
autostart=true
autorestart=true
stopwaitsecs=130

[program:atelier-documents]
command=php /var/www/atelier/private-app/artisan queue:work database --queue=documents,backups --sleep=2 --tries=3 --max-time=3600
numprocs=1
user=www-data
autostart=true
autorestart=true
stopwaitsecs=130
```

Deploy ke baad: `php artisan migrate --force`, `php artisan optimize`, `php artisan queue:restart`.

**Nginx** `.htaccess` nahi padhta, isliye yeh do block zaroori hain:

```nginx
location / { try_files $uri $uri/ /index.php?$query_string; }
location ~* \.(css|js|woff2?|svg|png|jpe?g|webp|ico)$ {
    try_files $uri /index.php?$query_string;
    add_header Cache-Control "public, max-age=31536000, immutable";
}
```

**Backup:** roz raat `mysqldump --single-transaction`, file kisi doosri jagah (server se bahar) bhejiye, aur VPS snapshot on rakhiye.

### Bade server par kya badlega

| | 4 vCPU / 16 GB | 8 vCPU / 32 GB | 2 server (1000 company) |
|---|---|---|---|
| `pm.max_children` | 20 | 40 | 80 |
| `innodb_buffer_pool_size` | 6G | 14G | 44G |
| `max_connections` | 150 | 200 | 300 |
| atelier-fast worker | 3 | 5 | 10 |
| `META_SYNC_RUNNERS` | 2 | 4 | 8 |

## 6. Kab bada server lena hai

Inme se ek bhi baat roz dikhe to agla size lijiye:

- Peak ghante mein CPU 70% se upar 15 minute tak
- Leads page 1 second se zyada le
- `jobs` table mein 1000 se zyada kaam 10 minute se ruke hon
- Disk 70% bhar jaye

## 7. Kya test nahi hua

- Asli VPS par kuch nahi chala. Hisaab yeh maan kar hai ki VPS ka 1 vCPU laptop ke 1 thread se kareeb 2 guna tez hai. Upar ki company ginti isi wajah se aadhi rakhi hai.
- Meta, WhatsApp, email aur Razorpay ko asli call nahi bheji gayi.
- Bahut saare PDF ya file upload ek saath nahi chalaye.

VPS lene ke baad wahi test wahan 1 ghanta chala kar number pakke kar lene chahiye, customer laane se pehle.
