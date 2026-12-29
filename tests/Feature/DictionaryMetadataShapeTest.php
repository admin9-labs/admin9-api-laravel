<?php

namespace Tests\Feature;

use App\Models\DictionaryItem;
use App\Models\DictionaryType;
use App\Support\ApiRouting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class DictionaryMetadataShapeTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    #[TestWith(['{}', '[]'])]
    #[TestWith(['["a","b"]', '{"0":"a","1":"b"}'])]
    #[TestWith(['{"empty":"","text":" keep "}', '{"empty":null,"text":"keep"}'])]
    #[TestWith(['[]', '{}'])]
    #[TestWith(['{"0":"zero","1":"one"}', '["zero","one"]'])]
    #[TestWith(['{"1":"a","3":"b"}', '["a","b"]'])]
    #[TestWith(['{"one":"a","three":"b"}', 'null'])]
    #[TestWith(['{"map":{"1":"a","3":"b"}}', '{"map":["a","b"]}'])]
    #[TestWith(['{"extra":{},"list":[]}', '{"extra":[],"list":{}}'])]
    #[TestWith(['{"code":"007","count":0,"enabled":false,"none":null,"ratio":1.5}', '{"code":7,"count":0,"enabled":false,"none":null,"ratio":1.5}'])]
    #[TestWith(['[{},[],{"0":false,"1":null},{"01":"007","a.b":"x","*":2}]', '[[],[],[false,null],{}]'])]
    #[TestWith(['null', '{}'])]
    public function test_create_and_patch_preserve_json_types_keys_and_audit_changes(string $input, string $other): void
    {
        $this->withToken($this->managerTokenFor([
            'system.dictionary.create', 'system.dictionary.update', 'system.dictionary.view', 'system.activity-log.view',
        ]));
        $type = DictionaryType::factory()->create();
        $meta = json_decode($input, flags: JSON_THROW_ON_ERROR);
        $replacement = json_decode($other, flags: JSON_THROW_ON_ERROR);
        $created = $this->postJson(route('admin.dictionary-items.store'), [
            'dictionary_type_id' => $type->id, 'name' => 'Shape', 'code' => 'shape', 'meta' => $meta,
        ]);
        $id = $this->data($created)->id;
        $this->assertRoundTrip($id, $type->id, $created, $meta);
        $this->assertAudit($id, 'created', $meta);

        $patch = route('admin.dictionary-items.update', $id);
        $changed = $this->patchJson($patch, ['meta' => $replacement]);
        $this->assertShape($replacement, $this->data($changed)->meta);
        $this->assertAudit($id, 'updated', $replacement, $meta);

        $restored = $this->patchJson($patch, ['meta' => $meta]);
        $this->assertRoundTrip($id, $type->id, $restored, $meta);
        $this->assertAudit($id, 'updated', $meta, $replacement);
    }

    public function test_existing_dictionary_and_audit_json_are_read_without_rewriting_or_guessing_types(): void
    {
        $this->withToken($this->managerTokenFor(['system.dictionary.view', 'system.dictionary.update', 'system.activity-log.view']));
        $item = DictionaryItem::factory()->create();
        $original = '{"0":{"token":"private"},"3":[{},[],{"secret":"private","1":"ok"}]}';
        $clean = json_decode('{"0":{},"3":[{},[],{"1":"ok"}]}', flags: JSON_THROW_ON_ERROR);
        $row = DB::table('dictionary_items')->where('id', $item->id);
        $row->update(['meta' => $original]);
        $id = DB::table('activity_log')->insertGetId([
            'log_name' => 'admin', 'description' => 'Existing', 'subject_type' => $item->getMorphClass(),
            'subject_id' => $item->id, 'event' => 'updated',
            'properties' => '{"attributes":{"meta":'.$original.'},"old":{"meta":[]}}',
        ]);
        $history = DB::table('activity_log')->where('id', $id);
        $raw = $row->value('meta');
        $audit = $history->value('properties');

        $this->assertShape(json_decode($original), $this->data($this->getJson(route('admin.dictionary-items.show', $item)))->meta);
        $record = $this->data($this->getJson(ApiRouting::adminPath('/activity-logs')))[0];
        $this->assertShape($clean, $record->properties->attributes->meta);
        $this->assertSame([], $record->properties->old->meta);
        $this->patchJson(route('admin.dictionary-items.update', $item), ['name' => 'Rename'])->assertOk();
        $this->assertSame($raw, $row->value('meta'));

        $this->patchJson(route('admin.dictionary-items.update', $item), [
            'meta' => json_decode('{"secret":"private","list":[{"password":"private"}]}'),
        ])->assertOk();
        $this->assertAudit($item->id, 'updated', json_decode('{"list":[{}]}'), $clean);
        $this->assertSame($audit, $history->value('properties'));
    }

    public function test_audit_redacts_padded_urls_in_current_and_previous_values_without_trimming_other_text(): void
    {
        $this->withToken($this->managerTokenFor(['system.dictionary.create', 'system.dictionary.update', 'system.activity-log.view']));
        $text = "  keep this text \t";
        $url = " \thttps://audit-user:private@example.test/image?keep=1&signature=private#token=private&part=2 \n";
        $safe = 'https://example.test/image?keep=1#part=2';
        $meta = ['nested' => [['url' => $url, 'text' => $text]]];
        $created = $this->postJson(route('admin.dictionary-items.store'), [
            'dictionary_type_id' => DictionaryType::factory()->create()->id, 'name' => 'Image', 'code' => 'image', 'meta' => $meta,
        ])->assertOk()->assertJsonPath('data.meta', $meta);
        $id = $created->json('data.id');
        $this->patchJson(route('admin.dictionary-items.update', $id), ['meta' => $meta + ['revision' => 2]])
            ->assertOk()->assertJsonPath('data.meta.nested.0.url', $url);
        $stored = DB::table('dictionary_items')->where('id', $id)->value('meta');
        $this->assertSame($url, json_decode($stored, true, flags: JSON_THROW_ON_ERROR)['nested'][0]['url']);

        $audits = DB::table('activity_log')->where('subject_type', DictionaryItem::class)->orderBy('id')->pluck('properties');
        $this->assertCount(2, $audits);
        foreach ($audits as $index => $raw) {
            $this->assertStringNotContainsString('private', $raw);
            $this->assertStringNotContainsString('audit-user', $raw);
            $properties = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $expected = ['url' => $safe, 'text' => $text];
            $this->assertEquals($expected, $properties['attributes']['meta']['nested'][0]);
            if ($index === 1) {
                $this->assertEquals($expected, $properties['old']['meta']['nested'][0]);
            }
        }

        $history = DB::table('activity_log')->insertGetId([
            'log_name' => 'admin', 'description' => 'History', 'subject_type' => DictionaryItem::class, 'subject_id' => $id,
            'properties' => json_encode(['attributes' => ['meta' => $meta], 'old' => ['meta' => $meta]], JSON_THROW_ON_ERROR),
        ]);
        $this->getJson(route('admin.activity-logs.index'))->assertOk()->assertDontSee('private')->assertDontSee('audit-user')
            ->assertJsonPath('data.0.properties.attributes.meta.nested.0.url', $safe)
            ->assertJsonPath('data.0.properties.old.meta.nested.0.url', $safe)
            ->assertJsonPath('data.0.properties.old.meta.nested.0.text', $text);
        $this->assertStringContainsString('private', DB::table('activity_log')->where('id', $history)->value('properties'));
    }

    public function test_historical_nul_keys_keep_siblings_and_audit_redaction_but_new_writes_are_rejected(): void
    {
        $this->withToken($this->managerTokenFor([
            'system.dictionary.create', 'system.dictionary.view', 'system.dictionary.update', 'system.activity-log.view',
        ]));
        $item = DictionaryItem::factory()->create();
        $meta = [
            "\0label" => 1, "\x01\0label" => 3, 'sibling' => 'ok', 'token' => 'hidden',
            'literal' => '\u0000', 'text' => "a\x01\0b",
            'empty' => new stdClass, 'map' => (object) ['a', 'b'], 'nested' => [["\0label" => 2]],
        ];
        $row = DB::table('dictionary_items')->where('id', $item->id);
        $row->update(['meta' => json_encode($meta, JSON_THROW_ON_ERROR)]);
        $properties = ['attributes' => ['meta' => $meta, 'name' => 'History'], 'old' => ['meta' => json_encode($meta, JSON_THROW_ON_ERROR)]];
        $id = DB::table('activity_log')->insertGetId([
            'log_name' => 'admin', 'description' => 'Existing', 'subject_type' => $item->getMorphClass(), 'subject_id' => $item->id,
            'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
        ]);
        $history = DB::table('activity_log')->where('id', $id);
        $before = $row->value('meta');
        $audit = $history->value('properties');
        $count = DB::table('activity_log')->count();

        $this->getJson(route('admin.dictionary-items.show', $item))->assertOk()
            ->assertJsonPath("data.meta.\0label", 1)->assertJsonPath('data.meta.sibling', 'ok')
            ->assertJsonPath("data.meta.\x01\0label", 3)->assertJsonPath('data.meta.text', "a\x01\0b")
            ->assertJsonPath('data.meta.literal', '\u0000')->assertJsonPath("data.meta.nested.0.\0label", 2)
            ->assertSee('"empty":{}', false)->assertSee('"map":{"0":"a","1":"b"}', false);
        $this->getJson(route('admin.activity-logs.index'))->assertOk()->assertDontSee('hidden')
            ->assertJsonPath("data.0.properties.attributes.meta.\0label", 1)
            ->assertJsonPath('data.0.properties.attributes.meta.sibling', 'ok')
            ->assertJsonPath('data.0.properties.attributes.name', 'History')
            ->assertJsonPath("data.0.properties.old.meta.\0label", 1);

        $this->postJson(route('admin.dictionary-items.store'), [
            'dictionary_type_id' => $item->dictionary_type_id, 'name' => 'New', 'code' => 'new', 'meta' => $meta,
        ])->assertUnprocessable()->assertJsonValidationErrors('meta');
        $this->patchJson(route('admin.dictionary-items.update', $item), ['meta' => $meta])
            ->assertUnprocessable()->assertJsonValidationErrors('meta');
        $this->assertSame($before, $row->value('meta'));
        $this->assertDatabaseCount('dictionary_items', 1);
        $this->assertDatabaseCount('activity_log', $count);

        $this->patchJson(route('admin.dictionary-items.update', $item), ['meta' => ['fixed' => true]])->assertOk();
        $this->getJson(route('admin.activity-logs.index'))->assertOk()->assertDontSee('hidden')
            ->assertJsonPath("data.0.properties.old.meta.\0label", 1)
            ->assertJsonPath('data.0.properties.old.meta.sibling', 'ok')
            ->assertJsonPath('data.0.properties.attributes.meta.fixed', true);
        $this->assertSame($audit, $history->value('properties'));
    }

    private function assertRoundTrip(int $id, int $typeId, TestResponse $write, mixed $meta): void
    {
        $raw = DB::table('dictionary_items')->where('id', $id)->value('meta');
        $this->assertShape($meta, $raw === null ? null : json_decode($raw, flags: JSON_THROW_ON_ERROR));
        $this->assertShape($meta, $this->data($write)->meta);
        $this->assertShape($meta, $this->data($this->getJson(route('admin.dictionary-items.show', $id)))->meta);
        $this->assertShape($meta, $this->data($this->getJson(route('admin.dictionary-items.index')))[0]->meta);
        $this->assertShape($meta, $this->data($this->getJson(route('admin.dictionary-types.show', $typeId)))->items[0]->meta);
    }

    private function assertAudit(int $id, string $event, mixed $meta, mixed $old = null): void
    {
        $record = $this->data($this->getJson(ApiRouting::adminPath('/activity-logs')))[0];
        $this->assertSame($id, $record->subject_id);
        $this->assertSame($event, $record->event);
        $raw = DB::table('activity_log')->where('id', $record->id)->value('properties');
        foreach ([json_decode($raw, flags: JSON_THROW_ON_ERROR), $record->properties] as $properties) {
            $this->assertShape($meta, $properties->attributes->meta);
            if ($event === 'updated') {
                $this->assertShape($old, $properties->old->meta);
            }
        }
    }

    private function data(TestResponse $response): mixed
    {
        return json_decode($response->assertOk()->getContent(), flags: JSON_THROW_ON_ERROR)->data;
    }

    private function assertShape(mixed $expected, mixed $actual): void
    {
        if ($expected instanceof stdClass) {
            $this->assertInstanceOf(stdClass::class, $actual);
            $this->assertCount(count((array) $expected), (array) $actual);
            foreach ($expected as $key => $value) {
                $this->assertTrue(property_exists($actual, $key));
                $this->assertShape($value, $actual->{$key});
            }
        } elseif (is_array($expected)) {
            $this->assertIsArray($actual);
            $this->assertSame(array_keys($expected), array_keys($actual));
            foreach ($expected as $key => $value) {
                $this->assertShape($value, $actual[$key]);
            }
        } else {
            $this->assertSame($expected, $actual);
        }
    }
}
