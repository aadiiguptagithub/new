<?php

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;

final class FoundationTest extends TestCase
{
    public function test_reference_prototypes_are_preserved(): void
    {
        $root = dirname(__DIR__, 3);
        $this->assertSame('a0d67f1671dba98bf40be18a8e16d426c8ca097e16f99295dcdae132fbe11911', hash_file('sha256', $root.'/reference-ui/atelier-boq-manager-orange-v61.html'));
        $this->assertSame('f28187e08d4fb2c0272be7f792f2fc81275dbc616d591a90215aa2c2e1722e25', hash_file('sha256', $root.'/reference-ui/atelier-boq-super-admin-orange-v4.html'));
    }

    public function test_preimplementation_documents_and_lockfiles_exist(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['docs/architecture.md', 'docs/feature-inventory.md', 'docs/threat-model.md', 'docs/openapi.yaml', 'AGENTS.md', 'laravel/composer.lock', 'laravel/package-lock.json'] as $file) {
            $this->assertFileExists($root.'/'.$file);
        }
    }

    public function test_runtime_has_no_prohibited_dependencies(): void
    {
        $lock = json_decode(file_get_contents(dirname(__DIR__, 2).'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $packages = array_column($lock['packages'], 'name');
        $this->assertNotContains('laravel/horizon', $packages);
        $this->assertNotContains('predis/predis', $packages);
        $this->assertFalse(extension_loaded('redis'));
    }
}
