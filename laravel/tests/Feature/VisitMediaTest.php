<?php

use App\Domain\Crm\VisitMedia;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('visit uploads verify MIME, extensions and separate size limits', function () {
    $fixture = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $fixture['plan']->published_version_id)->update(['storage_limit_bytes' => 10485760]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test';
    $lead = $this->postJson($base.'/api/v1/leads', ['name' => 'Office media', 'phone' => '+919876500152',
        'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $task = $this->postJson($base.'/api/v1/leads/'.$lead.'/tasks', [
        'kind' => 'site_visit', 'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
        'assignee' => DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->value('public_id'),
        'location' => 'Sample site', 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    $url = "$base/site-visits/$lead/$task/attachments";
    $photo = UploadedFile::fake()->image('photo.jpg', 8, 8)->get();
    $pdf = "%PDF-1.4\n1 0 obj <<>> endobj\n%%EOF";
    foreach (['photo.jpg.php' => $photo, 'photo.php.jpg' => $photo, 'photo.jpg' => $pdf,
        'movie.mp4' => $photo, 'x.docx' => $pdf, 'book.xlsx' => $photo, 'photo.png' => $photo,
        'file.pdf' => "%PDF-1.4\n/JavaScript\n%%EOF"] as $name => $body) {
        expect(fn () => VisitMedia::inspect(UploadedFile::fake()->createWithContent($name, $body)))->toThrow(ValidationException::class);
    }
    foreach (['photo.jpg' => 10, 'video.mp4' => 10, 'plan.pdf' => 5, 'price.xlsx' => 5, 'scope.docx' => 5] as $name => $limit) {
        $file = UploadedFile::fake()->createWithContent($name, str_repeat('a', $limit * 1048576 + 1));
        expect(fn () => VisitMedia::inspect($file))->toThrow(ValidationException::class, $limit.' MB');
    }
    expect(VisitMedia::inspect(UploadedFile::fake()->createWithContent('file.jpg', $photo)->size(10240))[0])->toBe('photo');
    expect(VisitMedia::inspect(UploadedFile::fake()->createWithContent('file.pdf', $pdf)->size(5120))[0])->toBe('pdf');
    foreach (['docx' => ['word/document.xml', 'wordprocessingml.document', 'document'], 'xlsx' => ['xl/workbook.xml', 'spreadsheetml.sheet', 'workbook']] as $ext => [$part, $type, $root]) {
        $path = tempnam(sys_get_temp_dir(), 'office');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types><Override PartName="/'.$part.'" ContentType="application/vnd.openxmlformats-officedocument.'.$type.'.main+xml"/></Types>');
        $zip->addFromString($part, '<'.$root.'></'.$root.'>');
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);
        $id = $this->postJson($url, ['files' => [UploadedFile::fake()->createWithContent('test.'.$ext, $bytes)]])
            ->assertCreated()->json('attachments.0.id');
        $this->get($url.'/'.$id.'?inline=1')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.'.$type);
        $this->deleteJson($url.'/'.$id)->assertOk();
        expect(VisitMedia::inspect(UploadedFile::fake()->createWithContent('file.'.$ext, $bytes)->size(5120))[0])->toBe('document');
        expect(fn () => VisitMedia::inspect(UploadedFile::fake()->createWithContent($ext === 'docx' ? 'doc.xlsx' : 'sheet.docx', $bytes)))->toThrow(ValidationException::class);
    }
});

test('visit folders convert media, isolate access and purge stored files after deletion', function () {
    $fixture = $this->entitlementFixture();
    $tenant = $fixture['tenant']->id;
    DB::table('plan_versions')->where('id', $fixture['plan']->published_version_id)->update(['storage_limit_bytes' => 10485760]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test';
    $lead = $this->postJson($base.'/api/v1/leads', ['name' => 'Visit upload test', 'phone' => '+919876500112',
        'source' => 'manual', 'request_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $task = $this->postJson($base.'/api/v1/leads/'.$lead.'/tasks', [
        'kind' => 'site_visit', 'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
        'assignee' => DB::table('memberships')->where('tenant_id', $tenant)->value('public_id'),
        'location' => 'Sample site', 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    $url = "$base/site-visits/$lead/$task";
    $folder = $this->postJson($url.'/folders', ['name' => 'Hall'])->assertOk()->json('folder');
    $this->patch($url.'/folders/'.$folder, ['name' => 'Living room'])->assertRedirectContains('section=files')->assertRedirectContains('visit_folder='.$folder);
    $this->postJson($url.'/folders', ['name' => '../outside'])->assertUnprocessable();
    $this->get($url.'?section=files')->assertOk()->assertSee('Living room')->assertSee('Delete folder')
        ->assertSee('data-visit-manager', false)->assertSee('data-vm-folder="'.$folder.'"', false)
        ->assertSee('data-vm-panel="'.$folder.'"', false);
    $path = tempnam(sys_get_temp_dir(), 'clip');
    (new Process([config('visit_media.ffmpeg'), '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=blue:s=80x60:d=0.5', '-c:v', 'libx264', '-f', 'mp4', $path]))->mustRun();
    $video = UploadedFile::fake()->createWithContent('hall.mp4', file_get_contents($path))->size(10240);
    unlink($path);
    $files = $this->postJson($url.'/attachments', ['folder' => $folder, 'files' => [
        $video, UploadedFile::fake()->image('view.jpg', 16, 16),
    ]])->assertCreated()->json('attachments');
    expect($files[0]['mime_type'])->toBe('video/webm')->and($files[1]['mime_type'])->toBe('image/webp');
    $this->get($url.'/files/'.$files[0]['id'].'?inline=1')->assertOk()->assertHeader('Content-Type', 'video/webm');
    $this->get($url.'?section=files&visit_folder='.$folder)->assertOk()
        ->assertSee('data-vm-folder="'.$folder.'" aria-pressed="true"', false)
        ->assertSee('name="folder" value="'.$folder.'"', false)
        ->assertSee('hall.webm')->assertSee('view.webp')->assertSee('2 files');
    $paths = DB::table('lead_task_attachments')->where('tenant_id', $tenant)->pluck('stored_path')->map(fn ($p) => storage_path('app/private/'.$p));
    foreach ($paths as $p) {
        expect(is_file($p))->toBeTrue();
    }
    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    $this->deleteJson($url.'/folders/'.$folder)->assertNotFound();
    $this->signIntoPanel($fixture['user']);
    $this->deleteJson($url.'/folders/'.$folder)->assertOk();
    foreach ($paths as $p) {
        expect(file_exists($p))->toBeFalse();
    }
    expect(is_dir(dirname($paths->first())))->toBeFalse();
    $single = $this->postJson($url.'/attachments', ['files' => [UploadedFile::fake()->image('temporary.png')]])->assertCreated()->json('attachments.0.id');
    $singlePath = storage_path('app/private/'.DB::table('lead_task_attachments')->where('public_id', $single)->value('stored_path'));
    expect(is_file($singlePath))->toBeTrue();
    $this->deleteJson($url.'/attachments/'.$single)->assertOk();
    expect(file_exists($singlePath))->toBeFalse();
    $folder = $this->postJson($url.'/folders', ['name' => 'Bedroom'])->assertOk()->json('folder');
    $this->postJson($url.'/attachments', ['folder' => $folder, 'files' => [UploadedFile::fake()->image('other.png'), $video]])->assertCreated();
    $leadFiles = DB::table('lead_task_attachments')->where('tenant_id', $tenant)->pluck('stored_path');
    $p = storage_path('app/private/'.DB::table('lead_task_attachments')->where('tenant_id', $tenant)->value('stored_path'));
    expect(is_file($p))->toBeTrue();
    $this->deleteJson($base.'/leads/'.$lead)->assertSuccessful();
    expect(file_exists($p))->toBeFalse();
    foreach ($leadFiles as $path) {
        expect(file_exists(storage_path('app/private/'.$path)))->toBeFalse();
    }
    expect(DB::table('visit_folders')->where('tenant_id', $tenant)->exists())->toBeFalse();
});
