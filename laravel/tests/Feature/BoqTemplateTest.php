<?php

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqLineEditor;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\Support\Reports;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function templateDocument(TestCase $test, string $name = 'Room template', array $extra = []): array
{
    return $test->postJson('http://app.atelier.test/api/v1/boq-templates', array_replace([
        'name' => $name, 'kind' => 'template', 'type' => 'room', 'request_key' => (string) Str::uuid(),
    ], $extra))->assertCreated()->json();
}

function templateMutation(TestCase $test, array $document, string $operation, array $extra = [], int $status = 200): array
{
    return $test->postJson('http://app.atelier.test/api/v1/boq-templates/'.$document['document'].'/'.$operation,
        ['revision' => $document['revision'], 'request_key' => (string) Str::uuid()] + $extra)->assertStatus($status)->json();
}

test('D4-B hierarchy rejects cycles, validates exact sibling order and stale edits', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $doc = templateDocument($this);
    $a = templateMutation($this, $doc, 'group', ['name' => 'Bedroom', 'type' => 'room']);
    $b = templateMutation($this, $a, 'group', ['name' => 'Kitchen', 'type' => 'room']);
    $child = templateMutation($this, $b, 'group', ['name' => 'Carpentry', 'type' => 'work', 'parent' => $a['group']]);
    templateMutation($this, $child, 'move', ['group' => $a['group'], 'parent' => $child['group'], 'name' => 'Bedroom'], 422);
    templateMutation($this, $child, 'order', ['kind' => 'groups', 'order' => [$b['group']]], 422);
    templateMutation($this, $child, 'order', ['kind' => 'groups', 'order' => [$a['group'], $a['group']]], 422);
    $ordered = templateMutation($this, $child, 'order', ['kind' => 'groups', 'order' => [$b['group'], $a['group']]]);
    $show = $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$doc['document'])->assertOk();
    expect(array_column($show->json('groups'), 'name'))->toBe(['Kitchen', 'Bedroom', 'Carpentry']);
    templateMutation($this, $child, 'update', ['name' => 'stale', 'status' => 'active'], 409);
    templateMutation($this, $ordered, 'remove-group', ['group' => $a['group']], 409);
    $removed = templateMutation($this, $ordered, 'remove-group', ['group' => $child['group']]);
    templateMutation($this, $removed, 'remove-group', ['group' => $a['group']]);
});

test('D4-B selected subtree applies with immutable rate versions, replay safety and independent clone', function () {
    $fixture = $this->entitlementFixture();
    $context = app(TenantContext::class);
    $context->set($fixture['tenant']->id);
    $catalogue = app(BoqCatalogueService::class);
    $cat = $catalogue->createCategory(['name' => 'Carpentry']);
    $unit = $catalogue->createUnit(['code' => 'nos', 'name' => 'Number', 'measurement_type' => 'count']);
    $itemData = ['name' => 'Cabinet', 'code' => 'CAB1', 'category' => $cat->public_id, 'unit' => $unit->public_id, 'material_rate' => '120.25', 'labour_rate' => '30.00'];
    $item = $catalogue->createItem($fixture['user'], $itemData);
    $oldVersion = $item->currentVersion;
    $lead = app(LeadDirectory::class)->record(['name' => 'Scope enquiry', 'source' => 'website'], (string) Str::uuid(), $fixture['user']->id);
    $context->clear();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $doc = templateDocument($this);
    $root = templateMutation($this, $doc, 'group', ['name' => 'Bedroom', 'type' => 'room']);
    $work = templateMutation($this, $root, 'group', ['name' => 'Joinery', 'type' => 'work', 'parent' => $root['group']]);
    $other = templateMutation($this, $work, 'group', ['name' => 'Unselected room', 'type' => 'room']);
    $line = templateMutation($this, $other, 'line', ['group' => $work['group'], 'catalogue_version' => $oldVersion->public_id, 'quantity' => '2.1250']);
    templateMutation($this, $line, 'line', ['group' => $work['group'], 'catalogue_version' => $oldVersion->public_id, 'quantity' => '0.0000'], 422);
    $context->set($fixture['tenant']->id);
    $catalogue->updateItem($fixture['user'], $item, array_replace($itemData, ['material_rate' => '999.99']), 1);
    $context->clear();
    BoqWorkspaceFixture::boqOn($lead->public_id);
    $scope = templateDocument($this, 'Lead scope', ['kind' => 'scope', 'type' => 'project', 'lead' => $lead->public_id]);
    $payload = ['revision' => $line['revision'], 'request_key' => (string) Str::uuid(), 'target' => $scope['document'], 'target_revision' => 1, 'root' => $root['group']];
    $url = 'http://app.atelier.test/api/v1/boq-templates/'.$doc['document'].'/apply';
    $applied = $this->postJson($url, $payload)->assertOk()->json();
    expect($applied['groups'])->toBe(2)->and($applied['items'])->toBe(1);
    $this->postJson($url, $payload)->assertOk()->assertExactJson($applied);
    $this->postJson($url, array_replace($payload, ['root' => $other['group']]))->assertConflict();
    $copy = $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$scope['document'])->assertOk()->json();
    expect($copy['groups'])->toHaveCount(2)->and($copy['lines'])->toHaveCount(1)
        ->and($copy['lines'][0]['quantity'])->toBe('2.1250')->and($copy['lines'][0]['material_rate_minor'])->toBe(12025);
    templateMutation($this, $line, 'move', ['group' => $root['group'], 'parent' => null, 'name' => 'Renamed source']);
    $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$scope['document'])->assertOk()->assertJsonPath('groups.0.name', 'Bedroom');
    $clone = templateMutation($this, $applied, 'clone', ['name' => 'Saved lead room', 'root' => $copy['groups'][0]['public_id']], 201);
    expect($clone['document'])->not->toBe($scope['document']);
    $this->get('http://app.atelier.test/boq-templates/'.$clone['document'])->assertOk()->assertSee('Saved lead room')->assertSee('Group and item ordering');
    $this->get('http://app.atelier.test/boq-templates')->assertOk()->assertSee('Template library');
    if (getenv('ATELIER_D4B_RENDER') === '1') {
        $rendered = $this->get('http://app.atelier.test/boq-templates/'.$doc['document'])->assertOk();
        file_put_contents(base_path('../artifacts/private/d4b-template.html'), $rendered->getContent());
    }
    $second = $this->postJson($url, array_replace($payload, ['request_key' => (string) Str::uuid(), 'revision' => $line['revision'] + 1, 'target_revision' => $applied['revision']]))->assertOk()->json();
    $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$scope['document'])->assertOk()->assertJsonCount(4, 'groups')->assertJsonCount(2, 'lines');
    $this->postJson($url, array_replace($payload, ['request_key' => (string) Str::uuid(), 'revision' => $line['revision'] + 1]))->assertConflict();
    $edited = templateMutation($this, $second, 'edit-line', ['line' => $copy['lines'][0]['public_id'], 'quantity' => '3.5000']);
    $deleted = templateMutation($this, $edited, 'remove-line', ['line' => $copy['lines'][0]['public_id']]);
    $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$deleted['document'])->assertOk()->assertJsonCount(1, 'lines');
});

test('D4-B rejects cross tenant documents, lead, parent references and MySQL composite FK violations', function () {
    $a = $this->entitlementFixture();
    $b = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($a['user']);
    $docA = templateDocument($this, 'Private A');
    $groupA = templateMutation($this, $docA, 'group', ['name' => 'A room', 'type' => 'room']);
    $this->signIntoPanel($b['user']);
    $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$docA['document'])->assertNotFound();
    templateMutation($this, $groupA, 'clone', ['name' => 'Steal'], 404);
    $docB = templateDocument($this, 'B');
    templateMutation($this, $docB, 'group', ['name' => 'Bad', 'type' => 'room', 'parent' => $groupA['group']], 404);
    $bGroup = templateMutation($this, $docB, 'group', ['name' => 'B room', 'type' => 'room']);
    templateMutation($this, $bGroup, 'line', ['group' => $bGroup['group'], 'catalogue_version' => (string) Str::ulid(), 'quantity' => '1'], 404);
    $rowA = DB::table('boq_template_groups')->where('public_id', $groupA['group'])->firstOrFail();
    $rowB = DB::table('boq_templates')->where('public_id', $docB['document'])->firstOrFail();
    expect(fn () => DB::table('boq_template_groups')->insert(['tenant_id' => $b['tenant']->id, 'template_id' => $rowB->id,
        'parent_id' => $rowA->id, 'public_id' => (string) Str::ulid(), 'name' => 'Foreign', 'type' => 'work', 'position' => 1]))->toThrow(QueryException::class);
    $this->getJson('http://app.atelier.test/api/v1/boq-templates')->assertOk()->assertDontSee('Private A');
    $context = app(TenantContext::class);
    $context->set($a['tenant']->id);
    $lead = app(LeadDirectory::class)->record(['name' => 'A lead', 'source' => 'website'], (string) Str::uuid(), $a['user']->id);
    $context->clear();
    $this->postJson('http://app.atelier.test/api/v1/boq-templates', ['name' => 'Bad scope', 'kind' => 'scope', 'type' => 'project', 'lead' => $lead->public_id, 'request_key' => (string) Str::uuid()])->assertNotFound();
});

test('D4-B item ordering persists independently and same-tenant foreign-template parents are denied', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $doc = templateDocument($this);
    $a = templateMutation($this, $doc, 'group', ['name' => 'First', 'type' => 'room']);
    $other = templateDocument($this, 'Other document');
    $b = templateMutation($this, $other, 'group', ['name' => 'Foreign parent', 'type' => 'room']);
    templateMutation($this, $a, 'move', ['name' => 'First', 'group' => $a['group'], 'parent' => $b['group']], 404);
    $context = app(TenantContext::class);
    $context->set($fixture['tenant']->id);
    $catalogue = app(BoqCatalogueService::class);
    $cat = $catalogue->createCategory(['name' => 'Paint']);
    $unit = $catalogue->createUnit(['code' => 'lot', 'name' => 'Lot', 'measurement_type' => 'manual']);
    $item = $catalogue->createItem($fixture['user'], ['name' => 'Paint', 'code' => 'PAINT', 'category' => $cat->public_id, 'unit' => $unit->public_id, 'material_rate' => '10', 'labour_rate' => '5']);
    $context->clear();
    $one = templateMutation($this, $a, 'line', ['group' => $a['group'], 'catalogue_version' => $item->currentVersion->public_id, 'quantity' => '1']);
    $two = templateMutation($this, $one, 'line', ['group' => $a['group'], 'catalogue_version' => $item->currentVersion->public_id, 'quantity' => '2']);
    templateMutation($this, $two, 'order', ['kind' => 'items', 'parent' => $a['group'], 'order' => [$two['line'], $one['line']]]);
    $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$doc['document'])->assertOk()->assertJsonPath('lines.0.quantity', '2.0000');
});

test('D4-B roles, required lead, hostile fields, hierarchy depth and archive guard fail closed', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->getJson('http://app.atelier.test/api/v1/boq-templates')->assertUnauthorized();
    $this->signIntoPanel($fixture['user']);
    $doc = templateDocument($this, '<script>unsafe</script>');
    $this->get('http://app.atelier.test/boq-templates/'.$doc['document'])->assertOk()->assertDontSee('<script>unsafe</script>', false);
    $parent = null;
    $state = $doc;
    for ($i = 0; $i < 8; $i++) {
        $state = templateMutation($this, $state, 'group', ['name' => 'Level '.$i, 'type' => 'work', 'parent' => $parent]);
        $parent = $state['group'];
    }
    templateMutation($this, $state, 'group', ['name' => 'Too deep', 'type' => 'work', 'parent' => $parent], 422);
    $archived = templateMutation($this, $state, 'update', ['name' => 'Archived', 'status' => 'archived']);
    templateMutation($this, $archived, 'clone', ['name' => 'Denied'], 409);
    $payload = ['name' => 'No lead', 'kind' => 'scope', 'type' => 'project', 'request_key' => (string) Str::uuid()];
    $this->postJson('http://app.atelier.test/api/v1/boq-templates', $payload)->assertUnprocessable();
    $this->postJson('http://app.atelier.test/api/v1/boq-templates', $payload + ['tenant_id' => $fixture['tenant']->id])->assertUnprocessable();
    foreach (['viewer', 'sales'] as $role) {
        DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->where('user_id', $fixture['user']->id)->update(['role' => $role]);
        $this->postJson('http://app.atelier.test/api/v1/boq-templates', array_replace($payload, ['kind' => 'template']))->assertForbidden();
    }
});

test('D4-B create replay, rollback, bounded pagination and indexed query count are stable', function () {
    // Session garbage collection is random maintenance, independent of list size.
    config(['session.lottery' => [0, 100]]);
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $payload = ['name' => 'Idempotent', 'kind' => 'template', 'type' => 'work', 'request_key' => (string) Str::uuid()];
    $url = 'http://app.atelier.test/api/v1/boq-templates';
    $doc = $this->postJson($url, $payload)->assertCreated()->json();
    $this->postJson($url, $payload)->assertCreated()->assertExactJson($doc);
    $this->postJson($url, array_replace($payload, ['name' => 'Changed']))->assertConflict();
    templateMutation($this, $doc, 'clone', ['name' => 'Rollback', 'root' => (string) Str::ulid()], 404);
    $this->assertDatabaseMissing('boq_templates', ['tenant_id' => $fixture['tenant']->id, 'name' => 'Rollback']);
    $this->getJson($url.'?kind=template&status=active')->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson($url.'?kind=template&status=active')->assertOk()->assertJsonCount(1, 'documents.data');
    $countOne = count(DB::getQueryLog());
    $queriesOne = DB::getQueryLog();
    $rows = [];
    for ($i = 0; $i < 49; $i++) {
        $rows[] = ['tenant_id' => $fixture['tenant']->id, 'public_id' => (string) Str::ulid(), 'name' => 'Template '.$i, 'kind' => 'template', 'type' => 'work'];
    }
    DB::table('boq_templates')->insert($rows);
    DB::flushQueryLog();
    $this->getJson($url.'?kind=template&status=active')->assertOk()->assertJsonCount(25, 'documents.data')->assertJsonPath('documents.total', 50);
    expect(count(DB::getQueryLog()))->toBe($countOne);
    DB::disableQueryLog();
    $plan = DB::select('EXPLAIN SELECT id FROM boq_templates WHERE tenant_id = ? AND kind = ? AND status = ? ORDER BY id DESC LIMIT 25', [$fixture['tenant']->id, 'template', 'active']);
    expect($plan[0]->key)->not->toBeNull();
    $this->getJson($url)->assertOk()->assertJsonMissingPath('documents.data.0.tenant_id')->assertJsonMissingPath('documents.data.0.id');
    if (getenv('ATELIER_REPORT_DIR')) {
        file_put_contents(Reports::path('query-plans.json'), json_encode(['directoryOneRowsQueries' => $countOne, 'directoryFiftyRowsQueries' => $countOne,
            'domainQueries' => count(array_filter($queriesOne, fn ($query) => str_contains($query['query'], 'boq_templates'))), 'explain' => $plan], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
});

test('V61 template draft metadata, type picker initialization and publication survive reload', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $draft = templateDocument($this, 'Reusable kitchen', ['type' => 'room', 'initialize_scope' => true, 'publication_status' => 'draft', 'description' => 'Kitchen finishes', 'property_type' => 'Residential']);
    $show = $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$draft['document'])->assertOk()->assertJsonPath('document.publication_status', 'draft')->assertJsonPath('document.property_type', 'Residential')->assertJsonCount(1, 'groups');
    $this->get('http://app.atelier.test/boq-templates/'.$draft['document'])->assertOk()->assertSee('Template Rooms')->assertSee('Publish Template')->assertSee('Kitchen finishes');
    $published = templateMutation($this, $draft, 'update', ['name' => 'Reusable kitchen', 'status' => 'active', 'publication_status' => 'published', 'description' => 'Updated finishes', 'property_type' => 'Apartment']);
    $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$draft['document'])->assertOk()->assertJsonPath('document.publication_status', 'published')->assertJsonPath('document.description', 'Updated finishes');
    $clone = templateMutation($this, $published, 'clone', ['name' => 'Independent kitchen'], 201);
    $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$clone['document'])->assertOk()->assertJsonPath('document.publication_status', 'draft')->assertJsonPath('document.property_type', 'Apartment')->assertJsonCount(1, 'groups');
    templateMutation($this, $published, 'update', ['name' => 'Hidden original', 'status' => 'archived']);
    $this->get('http://app.atelier.test/boq-templates')->assertOk()->assertDontSee('Hidden original')->assertSee('Independent kitchen')->assertSee('Add New Template');
    $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$clone['document'])->assertOk()->assertJsonPath('document.name', 'Independent kitchen');
    $this->get('http://app.atelier.test/boq-templates/'.$draft['document'].'?room='.Str::ulid())->assertNotFound();
});

test('V61 published work template composition keeps default rates, groups and copies independent', function () {
    $fixture = $this->entitlementFixture();
    $context = app(TenantContext::class);
    $context->set($fixture['tenant']->id);
    $catalogue = app(BoqCatalogueService::class);
    $category = $catalogue->createCategory(['name' => 'Joinery']);
    $unit = $catalogue->createUnit(['code' => 'nos', 'name' => 'Number', 'measurement_type' => 'count']);
    $item = $catalogue->createItem($fixture['user'], ['name' => 'Template cabinet', 'code' => 'T-CAB', 'category' => $category->public_id, 'unit' => $unit->public_id, 'material_rate' => '100', 'labour_rate' => '20']);
    $context->clear();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $work = templateDocument($this, 'Cabinet package', ['type' => 'work', 'initialize_scope' => true, 'publication_status' => 'draft']);
    $workGroup = $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$work['document'])->json('groups.0.public_id');
    $line = templateMutation($this, $work, 'line', ['group' => $workGroup, 'catalogue_version' => $item->currentVersion->public_id, 'quantity' => '2']);
    $edited = templateMutation($this, $line, 'edit-line', ['line' => $line['line'], 'quantity' => '3.5', 'material_rate' => '125.25', 'labour_rate' => '30', 'markup_percent' => '18']);
    $target = templateDocument($this, 'Room draft', ['initialize_scope' => true, 'publication_status' => 'draft']);
    $parent = $this->getJson('http://app.atelier.test/api/v1/boq-templates/'.$target['document'])->json('groups.0.public_id');
    $apply = ['target' => $target['document'], 'target_revision' => 1, 'parent' => $parent];
    templateMutation($this, $edited, 'apply', $apply, 409);
    $published = templateMutation($this, $edited, 'update', ['name' => 'Cabinet package', 'status' => 'active', 'publication_status' => 'published']);
    $copied = templateMutation($this, $published, 'apply', $apply);
    expect($copied['items'])->toBe(1)->and($copied['groups'])->toBe(1);
    $targetRow = DB::table('boq_templates')->where('public_id', $target['document'])->firstOrFail();
    $savedLine = DB::table('boq_template_lines')->where('template_id', $targetRow->id)->firstOrFail();
    $details = json_decode($savedLine->details, true);
    expect($details)->toMatchArray(['material_rate_minor' => 12525, 'labour_rate_minor' => 3000, 'markup_percent' => '18'])->and($savedLine->quantity)->toBe('3.5000')->and($savedLine->current_calculation_id)->toBeNull();
    templateMutation($this, $published, 'edit-line', ['line' => $line['line'], 'quantity' => '9', 'material_rate' => '999']);
    expect(DB::table('boq_template_lines')->where('id', $savedLine->id)->value('details'))->toBe($savedLine->details);
    $this->get('http://app.atelier.test/boq-templates/'.$target['document'])->assertOk()->assertSee('125.25')->assertSee('Template cabinet');
    templateMutation($this, $copied, 'edit-line', ['line' => $savedLine->public_id, 'quantity' => '1', 'material_rate' => '-1'], 422);
    templateMutation($this, $copied, 'edit-line', ['line' => $savedLine->public_id, 'quantity' => '1', 'group' => $workGroup], 404);
    $roomPublished = templateMutation($this, $copied, 'update', ['name' => 'Published room', 'status' => 'active', 'publication_status' => 'published']);
    $context->set($fixture['tenant']->id);
    $lead = app(LeadDirectory::class)->record(['name' => 'Template recipient', 'source' => 'manual'], (string) Str::uuid(), $fixture['user']->id);
    $context->clear();
    BoqWorkspaceFixture::boqOn($lead->public_id);
    $scope = templateDocument($this, 'Recipient BOQ', ['kind' => 'scope', 'type' => 'project', 'lead' => $lead->public_id]);
    $applied = templateMutation($this, $roomPublished, 'apply', ['target' => $scope['document'], 'target_revision' => 1]);
    $context->set($fixture['tenant']->id);
    $templates = app(BoqTemplateService::class);
    $scopeDocument = $templates->document($applied['document']);
    $appliedLine = $templates->lines($scopeDocument->id)->firstOrFail();
    $calculation = app(BoqLineEditor::class)->saveInline($fixture['user'], $scopeDocument, ['line' => $appliedLine->public_id, 'request_key' => (string) Str::uuid()]);
    expect($calculation['result']['measured_quantity'])->toBe('3.5000')->and($calculation['result']['markup_percent'])->toBe('18');
    $context->clear();
});
