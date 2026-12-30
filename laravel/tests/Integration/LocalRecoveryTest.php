<?php

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('Q09 application encrypted backup restores business data and rejects unsafe recovery inputs locally', function () {
    $filename = 'integration-'.Str::lower((string) Str::ulid()).'.json';
    $process = new Process([PHP_BINARY, '../tools/verify-local-recovery.php'], base_path(), ['APP_ENV' => 'testing', 'ATELIER_RECOVERY_REPORT' => $filename]);
    $process->setTimeout(180)->run();
    expect($process->getExitCode())->toBe(0, 'Sanitized recovery report records failures; do not print connection/SQL details.');
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    expect($result['passed'])->toBeTrue();
    expect($result['cleanup'])->toBeTrue();
    expect($result['sourcePreserved'])->toBeTrue();
    $report = json_decode(file_get_contents(base_path('../'.$result['report'])), true, flags: JSON_THROW_ON_ERROR);
    expect($report['restore']['businessTablesCompared'])->toBeGreaterThan(0);
    expect($report['restore']['allBusinessContentMatched'])->toBeTrue();
    expect($report['restore']['wrongKeyRejected'])->toBeTrue();
    expect($report['restore']['tamperRejected'])->toBeTrue();
    expect($report['restore']['nonemptyTargetRejected'])->toBeTrue();
    expect($report['credentialFilesBytePreserved'])->toBeTrue();
    expect($report['privateFile']['encryptedCopyAndRecoveredFileCompared'])->toBeTrue();
    expect($report['privateFile']['offsiteVerified'])->toBeFalse();
})->group('local-recovery')->skip(PHP_OS_FAMILY !== 'Windows' || ! is_file(dirname(__DIR__, 3).'/.tools/database.json'), 'Requires the explicitly provisioned local Windows MySQL recovery fixture; unavailable environments do not constitute recovery acceptance.');
