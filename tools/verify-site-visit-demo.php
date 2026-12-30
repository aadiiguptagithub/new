<?php

require __DIR__.'/../laravel/vendor/autoload.php';
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\TenantContext;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$phase = 'initialize';
try {
    $connection = DB::connection()->getConfig();
    if (! in_array($connection['host'], ['127.0.0.1', 'localhost'], true) || (int) $connection['port'] !== 3307) {
        throw new RuntimeException('Local database required.');
    }
    $tenant = DB::table('tenants')->where('public_id', '01M8TZT12WQ4DAD1SQPQXFKN9X')->firstOrFail();
    app(TenantContext::class)->set((int) $tenant->id);
    $accounts = [];
    foreach (['head' => 'site_visitor_lead', 'visitor' => 'site_visitor'] as $key => $role) {
        $accounts[$key] = DB::table('memberships as member')->join('users as user', 'user.id', '=', 'member.user_id')
            ->where('member.tenant_id', $tenant->id)->where('member.role', $role)->where('member.status', 'active')
            ->where('user.email', $key === 'head' ? 'sitevisitor-lead-demo@atelier.test' : 'sitevisitor-demo@atelier.test')
            ->firstOrFail(['member.id', 'member.public_id', 'member.onboarding_password_encrypted', 'user.email', 'user.id as user_id']);
    }
    $csrfFromHtml = function (string $html): string {
        if (preg_match('/name="_token"[^>]*value="([^"]+)"/', $html, $matches)
            || preg_match('/name="csrf-token"[^>]*content="([^"]+)"/', $html, $matches)) {
            return html_entity_decode($matches[1], ENT_QUOTES);
        }
        throw new RuntimeException('CSRF field was not found.');
    };
    $login = function (object $account) use ($csrfFromHtml, $tenant): array {
        $client = new Client(['base_uri' => 'http://app.atelier.test:8000', 'cookies' => new CookieJar(), 'http_errors' => false, 'allow_redirects' => false, 'timeout' => 40, 'proxy' => '']);
        $response = $client->get('/login');
        $csrf = $csrfFromHtml((string) $response->getBody());
        $response = $client->post('/login', ['form_params' => ['_token' => $csrf, 'email' => $account->email, 'password' => Crypt::decryptString($account->onboarding_password_encrypted)]]);
        if (str_contains($response->getHeaderLine('Location'), '/login/workspace-token')) {
            $challenge = $client->get('/login/workspace-token');
            $client->post('/login/workspace-token', ['form_params' => ['_token' => $csrfFromHtml((string) $challenge->getBody()), 'workspace_token' => app(WorkspaceDeviceToken::class)->ensureTenantToken((int) $tenant->id)['token']]]);
        }
        $response = $client->get('/site-visits');
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Demo login failed with HTTP '.$response->getStatusCode().'.');
        }

        return [$client, $csrfFromHtml((string) $response->getBody())];
    };
    $post = function (array $session, string $path, array $data): array {
        [$client, $csrf] = $session;
        $response = $client->post($path, ['headers' => ['Accept' => 'application/json', 'X-CSRF-TOKEN' => $csrf], 'form_params' => $data]);
        if ($response->getStatusCode() >= 300) {
            throw new RuntimeException('Request failed with HTTP '.$response->getStatusCode().'.');
        }

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    };
    $phase = 'head_login';
    $head = $login($accounts['head']);
    $lead = DB::table('leads')->where('tenant_id', $tenant->id)->where('name', '[Demo] Terrace Studio')->whereNull('archived_at')->firstOrFail();
    $phase = 'prepare_site_template';
    $template = app(LeadForms::class)->owned()->where('form.kind', 'questionnaire')->where('form.questionnaire_for_site_visits', true)
        ->where('version.title', '[Demo] Interior site checklist')->first();
    if ($template === null) {
        $template = app(LeadForms::class)->publish([
            'kind' => 'questionnaire', 'title' => '[Demo] Interior site checklist',
            'questionnaire_for_leads' => false, 'questionnaire_for_site_visits' => true,
            'fields' => app(LeadFormSchema::class)->fields("Room area (sq.ft) | number\nWall finish | select | | Laminate|Paint|Wallpaper\nSite observations | textarea"),
        ]);
    }
    $phase = 'head_assign_visit';
    $visit = DB::table('lead_tasks')->where('tenant_id', $tenant->id)->where('lead_id', $lead->id)->where('assignee_id', $accounts['visitor']->id)
        ->where('title', '[Demo] Visitor to team review')->where('kind', 'site_visit')->latest('id')->first();
    if ($visit === null) {
        $result = $post($head, '/site-visits', ['lead' => $lead->public_id, 'starts_at' => now('Asia/Kolkata')->addHour()->format('Y-m-d\TH:i'),
            'location' => '[Demo] Terrace Studio, living room', 'title' => '[Demo] Visitor to team review',
            'assignee' => $accounts['visitor']->public_id, 'request_key' => (string) Str::uuid()]);
        $visit = DB::table('lead_tasks')->where('tenant_id', $tenant->id)->where('public_id', $result['data']['id'])->firstOrFail();
    }
    $path = '/site-visits/'.$lead->public_id.'/'.$visit->public_id;
    $phase = 'visitor_login';
    $visitor = $login($accounts['visitor']);
    if ($visit->state === 'open') {
        $phase = 'visitor_start';
        $post($visitor, $path.'/workflow/start', []);
        $phase = 'visitor_upload_photo_and_document';
        $existingFiles = DB::table('lead_task_attachments')->where('tenant_id', $tenant->id)->where('task_id', $visit->id)->pluck('original_name')->all();
        $uploads = [];
        if (! in_array('Demo-site-photo.webp', $existingFiles, true)) {
            $image = imagecreatetruecolor(180, 90);
            imagefill($image, 0, 0, imagecolorallocate($image, 244, 241, 232));
            imagestring($image, 3, 16, 35, 'DEMO SITE PHOTO', imagecolorallocate($image, 50, 60, 75));
            ob_start();
            imagepng($image);
            $bytes = ob_get_clean();
            imagedestroy($image);
            $uploads[] = ['name' => 'files[]', 'filename' => 'Demo-site-photo.png', 'contents' => $bytes];
        }
        if (! in_array('Demo-floor-plan.pdf', $existingFiles, true)) {
            $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
            $uploads[] = ['name' => 'files[]', 'filename' => 'Demo-floor-plan.pdf', 'contents' => $pdf];
        }
        if ($uploads !== []) {
            $response = $visitor[0]->post($path.'/attachments', ['headers' => ['Accept' => 'application/json', 'X-CSRF-TOKEN' => $visitor[1]], 'multipart' => $uploads]);
            if ($response->getStatusCode() !== 201) {
                throw new RuntimeException('Demo upload failed with HTTP '.$response->getStatusCode().'.');
            }
        }
        $phase = 'visitor_use_existing_template';
        $report = json_decode(DB::table('lead_tasks')->where('id', $visit->id)->value('visit_report') ?? '{}', true);
        $copied = collect($report['visitor_questionnaires'] ?? [])->firstWhere('template_id', $template->public_id);
        if ($copied === null) {
            $result = $post($visitor, $path.'/notes/template', ['template' => $template->public_id, 'request_key' => (string) Str::uuid()]);
            $copied = ['id' => $result['id'], 'revision' => 1];
        }
        $answers = [];
        foreach (json_decode($template->fields, true) as $index => $field) {
            $answers[$index] = match ($field['type']) { 'number' => '180', 'select' => $field['options'][0] ?? '', 'date' => now()->format('Y-m-d'), default => '[Demo] Site data recorded for review' };
        }
        $post($visitor, $path.'/notes/answers', ['questionnaire_id' => $copied['id'], 'revision' => $copied['revision'], 'answers' => $answers]);
        $phase = 'visitor_create_own_questionnaire';
        $report = json_decode(DB::table('lead_tasks')->where('id', $visit->id)->value('visit_report'), true);
        $custom = collect($report['visitor_questionnaires'] ?? [])->firstWhere('title', '[Demo] Visitor measurements');
        if ($custom === null) {
            $result = $post($visitor, $path.'/notes/questionnaire', ['title' => '[Demo] Visitor measurements', 'questions' => "Wall width?\nSocket position?", 'save_as_template' => '0', 'request_key' => (string) Str::uuid()]);
            $custom = ['id' => $result['id'], 'revision' => 1];
        }
        $post($visitor, $path.'/notes/answers', ['questionnaire_id' => $custom['id'], 'revision' => $custom['revision'], 'answers' => ['0' => '[Demo] 12 ft', '1' => '[Demo] South wall']]);
        $phase = 'visitor_save_remark_and_submit';
        $post($visitor, $path.'/notes/remark', ['body' => '[Demo] Photos, floor plan and measurements saved for team review.', 'request_key' => (string) Str::uuid()]);
        $post($visitor, $path.'/workflow/submit', ['remarks' => '[Demo] Site inspection complete. Ready for Site Visitor Lead review.']);
    }
    $phase = 'head_review';
    $visit = DB::table('lead_tasks')->where('tenant_id', $tenant->id)->where('id', $visit->id)->firstOrFail();
    if ($visit->visit_review_state === 'pending') {
        $response = $head[0]->get($path.'?section=review');
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Review page failed with HTTP '.$response->getStatusCode().'.');
        }
        $post($head, $path.'/workflow/review', ['decision' => 'approved', 'remarks' => '[Demo] Site Visitor Lead reviewed the uploaded files, questionnaires and remarks.']);
    }
    $visit = DB::table('lead_tasks')->where('tenant_id', $tenant->id)->where('id', $visit->id)->firstOrFail();
    $report = json_decode($visit->visit_report, true);
    $files = DB::table('lead_task_attachments')->where('tenant_id', $tenant->id)->where('task_id', $visit->id)->count();
    if ($visit->state !== 'complete' || $visit->visit_review_state !== 'approved' || $files < 2 || count($report['visitor_questionnaires'] ?? []) < 2 || empty($visit->visit_started_at) || empty($visit->visit_submitted_at)) {
        throw new RuntimeException('The demo visit did not reach the expected completed and reviewed state.');
    }
    $phase = 'prepare_ready_demo_visit';
    $ready = DB::table('lead_tasks')->where('tenant_id', $tenant->id)->where('lead_id', $lead->id)->where('assignee_id', $accounts['visitor']->id)
        ->where('title', '[Demo] Ready for Site Visitor')->where('state', 'open')->whereNull('visit_started_at')->first();
    if ($ready === null) {
        $result = $post($head, '/site-visits', ['lead' => $lead->public_id, 'starts_at' => now('Asia/Kolkata')->addDay()->setTime(11, 0)->format('Y-m-d\TH:i'),
            'location' => '[Demo] Terrace Studio, living room', 'title' => '[Demo] Ready for Site Visitor',
            'assignee' => $accounts['visitor']->public_id, 'request_key' => (string) Str::uuid()]);
        $ready = DB::table('lead_tasks')->where('tenant_id', $tenant->id)->where('public_id', $result['data']['id'])->firstOrFail();
    }
    echo json_encode(['verified' => true, 'head_login' => true, 'visitor_login' => true, 'assignment' => true,
        'files' => $files, 'questionnaires' => count($report['visitor_questionnaires']), 'remarks' => count($report['visitor_remarks'] ?? []),
        'state' => $visit->state, 'review' => $visit->visit_review_state, 'duration_seconds' => $visit->visit_duration_seconds,
        'url' => 'http://app.atelier.test:8000'.$path,
        'ready_visit_url' => 'http://app.atelier.test:8000/site-visits/'.$lead->public_id.'/'.$ready->public_id], JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, json_encode(['verified' => false, 'failed_phase' => $phase, 'message' => 'Demo verification stopped. No credentials, cookies or tokens were logged.']).PHP_EOL);
    exit(1);
}
