<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('D5-A twenty independent concurrent MySQL conversion attempts create one client project link and quota claim', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $filename = 'd4d-browser-client-reference-'.strtolower((string) Str::ulid()).'.json';
    $environment = ['APP_ENV' => 'testing', 'BOQ_CALCULATION_FIXTURE' => $filename];
    $workers = [];
    try {
        $setup = new Process([PHP_BINARY, 'tests/Support/conversion-browser-fixture.php', 'setup'], base_path(), $environment);
        $setup->setTimeout(180)->mustRun();
        expect($setup->getOutput())->toBe('Conversion fixture ready');
        $path = base_path('../.tools/'.$filename);
        $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        for ($index = 0; $index < 20; $index++) {
            $workers[] = $process = new Process([PHP_BINARY, 'tests/Support/lead-conversion-worker.php', $filename, (string) Str::uuid()], base_path(), ['APP_ENV' => 'testing']);
            $process->setTimeout(180)->start();
        }
        touch($path.'.ready');
        $responses = [];
        foreach ($workers as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $responses[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }
        expect(array_unique(array_column($responses, 'project')))->toHaveCount(1);
        expect(array_unique(array_column($responses, 'client')))->toHaveCount(1);
        expect(array_unique(array_column($responses, 'conversion')))->toHaveCount(1);
        foreach (['clients', 'projects', 'lead_conversions'] as $table) {
            expect(DB::table($table)->where('tenant_id', $fixture['tenant_id'])->count())->toBe(1);
        }
        expect(DB::table('lead_activity')->where('tenant_id', $fixture['tenant_id'])->where('kind', 'lead.converted')->count())->toBe(1);
        expect(DB::table('boq_quotation_events')->where('tenant_id', $fixture['tenant_id'])->where('kind', 'converted')->count())->toBe(1);
        expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant_id'])->where('resource', 'projects')->value('used'))->toBe(1);
        expect(DB::table('quota_claims')->where('tenant_id', $fixture['tenant_id'])->where('resource', 'projects')->count())->toBe(1);
    } finally {
        foreach ($workers as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        if (is_file(base_path('../.tools/'.$filename))) {
            $cleanup = new Process([PHP_BINARY, 'tests/Support/conversion-browser-fixture.php', 'cleanup'], base_path(), $environment);
            $cleanup->setTimeout(180)->mustRun();
            expect($cleanup->getOutput())->toBe('Conversion fixture cleanup passed');
        }
    }
});
