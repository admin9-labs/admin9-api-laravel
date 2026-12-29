<?php

namespace Tests\Feature;

use App\Models\DictionaryItem;
use App\Models\DictionaryType;
use App\Support\ApiRouting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class DictionaryMetadataDepthTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    #[TestWith([508])]
    #[TestWith([509])]
    #[TestWith([510])]
    public function test_writes_reserve_room_for_the_audit_response_before_saving(int $depth): void
    {
        $this->withToken($this->managerTokenFor(['system.dictionary.create', 'system.dictionary.update']));
        $item = DictionaryItem::factory()->create(['meta' => ['keep' => true]])->refresh();
        $before = $item->getAttributes();
        $count = DB::table('activity_log')->count();
        $meta = $this->nestedMeta($depth);

        $this->postJson(route('admin.dictionary-items.store'), [
            'dictionary_type_id' => $item->dictionary_type_id, 'name' => 'Nested', 'code' => 'nested', 'meta' => $meta,
        ])->assertUnprocessable()->assertJsonValidationErrors('meta');
        $this->patchJson(route('admin.dictionary-items.update', $item), ['name' => 'Changed', 'meta' => $meta])
            ->assertUnprocessable()->assertJsonValidationErrors('meta');

        $this->assertDatabaseCount('dictionary_items', 1);
        $this->assertSame($before, $item->refresh()->getAttributes());
        $this->assertDatabaseCount('activity_log', $count);
    }

    public function test_deepest_supported_metadata_survives_creation_update_and_audit(): void
    {
        $this->withToken($this->managerTokenFor([
            'system.dictionary.create', 'system.dictionary.update', 'system.dictionary.view', 'system.activity-log.view',
        ]));
        $type = DictionaryType::factory()->create();
        $meta = $this->nestedMeta(507);
        $this->postJson(route('admin.dictionary-items.store'), [
            'dictionary_type_id' => $type->id, 'name' => 'Nested', 'code' => 'nested', 'meta' => $meta,
        ])->assertOk()->assertJsonPath('data.meta', $meta);

        $item = DictionaryItem::query()->sole();
        $this->assertSame($meta, $this->data('dictionary-types/'.$type->id)['items'][0]['meta']);
        $this->assertSame($meta, $this->data('dictionary-items')[0]['meta']);
        $this->assertSame($meta, $this->data('dictionary-items/'.$item->id)['meta']);
        $this->assertSame($meta, $this->data('activity-logs')[0]['properties']['attributes']['meta']);

        $changed = $this->nestedMeta(507, 2);
        $this->patchJson(route('admin.dictionary-items.update', $item), ['meta' => $changed])->assertOk();
        $audit = $this->data('activity-logs')[0]['properties'];
        $this->assertSame($meta, $audit['old']['meta']);
        $this->assertSame($changed, $audit['attributes']['meta']);
    }

    #[TestWith([508])]
    #[TestWith([509])]
    #[TestWith([510])]
    public function test_legacy_metadata_is_readable_and_repair_keeps_both_audit_snapshots(int $depth): void
    {
        $this->withToken($this->managerTokenFor(['system.dictionary.view', 'system.dictionary.update', 'system.activity-log.view']));
        $item = DictionaryItem::factory()->create();
        $meta = $this->nestedMeta($depth);
        $raw = json_encode($meta, JSON_THROW_ON_ERROR);
        $properties = json_encode([
            'attributes' => ['meta' => $meta, 'name' => 'Legacy', 'token' => 'hidden'],
            'old' => ['meta' => $meta],
        ], JSON_THROW_ON_ERROR);
        $row = DB::table('dictionary_items')->where('id', $item->id);
        $row->update(['meta' => $raw]);
        $id = DB::table('activity_log')->insertGetId([
            'log_name' => 'admin', 'description' => 'Legacy', 'subject_type' => $item->getMorphClass(),
            'subject_id' => $item->id, 'event' => 'updated', 'properties' => $properties,
        ]);

        $this->assertSame($depth <= 508 ? $meta : null, $this->data('dictionary-types/'.$item->dictionary_type_id)['items'][0]['meta']);
        $this->assertSame($depth <= 509 ? $meta : null, $this->data('dictionary-items')[0]['meta']);
        $this->assertSame($meta, $this->data('dictionary-items/'.$item->id)['meta']);
        $audit = $this->data('activity-logs')[0]['properties'];
        $this->assertSame(['meta' => null, 'name' => 'Legacy'], $audit['attributes']);
        $this->assertNull($audit['old']['meta']);
        $this->assertSame($raw, $row->value('meta'));

        $fixed = ['label' => 'ok'];
        $this->patchJson(route('admin.dictionary-items.update', $item), ['meta' => $fixed])->assertOk();
        $this->assertSame($fixed, $this->data('dictionary-types/'.$item->dictionary_type_id)['items'][0]['meta']);
        $this->assertSame($fixed, $this->data('dictionary-items')[0]['meta']);
        $this->assertSame($fixed, $this->data('dictionary-items/'.$item->id)['meta']);
        $repair = $this->data('activity-logs')[0];
        $this->assertSame('updated', $repair['event']);
        $this->assertNull($repair['properties']['old']['meta']);
        $this->assertSame($fixed, $repair['properties']['attributes']['meta']);
        $stored = DB::table('activity_log')->where('id', $repair['id'])->value('properties');
        $this->assertSame($meta, json_decode($stored, true, 1024, JSON_THROW_ON_ERROR)['old']['meta']);
        $this->assertSame($properties, DB::table('activity_log')->where('id', $id)->value('properties'));
    }

    /** @return array<array-key, mixed> */
    private function nestedMeta(int $depth, int $value = 1): array
    {
        return json_decode(str_repeat('[', $depth).$value.str_repeat(']', $depth), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<array-key, mixed> */
    private function data(string $path): array
    {
        $response = $this->getJson(ApiRouting::adminPath('/'.$path))->assertOk();

        return json_decode($response->getContent(), true, 1024, JSON_THROW_ON_ERROR)['data'];
    }
}
