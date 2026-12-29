<?php

namespace Tests\Feature;

use App\Models\DictionaryType;
use App\Models\SystemConfig;
use App\Support\ApiRouting;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminListInputValidationTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    #[DataProvider('invalidFilters')]
    public function test_invalid_query_values_return_validation_errors(string $path, string $permission, string $field, mixed $value): void
    {
        $token = $this->managerTokenFor([$permission]);

        $response = $this->getJson(ApiRouting::path('/admin/'.$path).'?'.http_build_query([$field => $value]), [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 422);

        $this->assertNotEmpty(array_filter(
            array_keys($response->json('errors')),
            static fn (string $key): bool => $key === $field || str_starts_with($key, $field.'.'),
        ));
    }

    /**
     * @return array<string, array{string, string, string, mixed}>
     */
    public static function invalidFilters(): array
    {
        return [
            'dictionary type name array' => ['dictionary-types', 'system.dictionary.view', 'name', ['bad']],
            'dictionary type keyword array' => ['dictionary-types', 'system.dictionary.view', 'keyword', ['bad']],
            'dictionary type unsearchable keyword' => ['dictionary-types', 'system.dictionary.view', 'keyword', "\x01"],
            'dictionary type zero page size' => ['dictionary-types', 'system.dictionary.view', 'page_size', 0],
            'dictionary type oversized page' => ['dictionary-types', 'system.dictionary.view', 'page_size', 101],
            'page offset overflow' => ['users', 'system.user.view', 'page', PHP_INT_MAX],
            'dictionary type zero page' => ['dictionary-types', 'system.dictionary.view', 'page', 0],
            'dictionary type wrong sort key' => ['dictionary-types', 'system.dictionary.view', 'sort', 'name'],
            'dictionary type unknown sort column' => ['dictionary-types', 'system.dictionary.view', 'sorts', 'name,-value'],
            'dictionary type missing sort column' => ['dictionary-types', 'system.dictionary.view', 'sorts', 'id,,name'],
            'dictionary type malformed sort direction' => ['dictionary-types', 'system.dictionary.view', 'sorts', '--name'],
            'dictionary item value array' => ['dictionary-items', 'system.dictionary.view', 'value', ['bad']],
            'dictionary item identifier array' => ['dictionary-items', 'system.dictionary.view', 'dictionary_type_id', ['bad']],
            'configuration keyword array' => ['system-configs', 'system.config.view', 'keyword', ['bad']],
            'configuration type array' => ['system-configs', 'system.config.view', 'type', ['bad']],
            'configuration key over schema limit' => ['system-configs', 'system.config.view', 'key', str_repeat('a', 151)],
            'login account array' => ['login-logs', 'system.login-log.view', 'account', ['bad']],
            'login account too long' => ['login-logs', 'system.login-log.view', 'account', str_repeat('a', 256)],
            'login subject zero' => ['login-logs', 'system.login-log.view', 'subject_id', 0],
            'login invalid boolean' => ['login-logs', 'system.login-log.view', 'successful', 'yes'],
            'activity subject array' => ['activity-logs', 'system.activity-log.view', 'subject_id', ['bad']],
            'activity causer negative' => ['activity-logs', 'system.activity-log.view', 'causer_id', -1],
            'activity event too long' => ['activity-logs', 'system.activity-log.view', 'event', str_repeat('a', 256)],
            'dictionary type name too long' => ['dictionary-types', 'system.dictionary.view', 'name', str_repeat('a', 101)],
            'dictionary item type zero' => ['dictionary-items', 'system.dictionary.view', 'dictionary_type_id', 0],
            'dictionary item invalid boolean' => ['dictionary-items', 'system.dictionary.view', 'is_active', 'yes'],
            'configuration type too long' => ['system-configs', 'system.config.view', 'type', str_repeat('a', 31)],
            'configuration invalid boolean' => ['system-configs', 'system.config.view', 'is_public', 'yes'],
            'activity invalid date' => ['activity-logs', 'system.activity-log.view', 'created_at', ['not-a-date', '2026-10-02']],
            'login keyed date range' => ['login-logs', 'system.login-log.view', 'created_at', ['from' => '2026-10-01', 'to' => '2026-10-02']],
            'nested page size' => ['dictionary-items', 'system.dictionary.view', 'page_size', ['bad']],
            'user page as array' => ['users', 'system.user.view', 'page', [1]],
            'user page size out of bounds' => ['users', 'system.user.view', 'page_size', 101],
            'user fixed ordering' => ['users', 'system.user.view', 'sorts', 'id'],
            'member old page size' => ['members', 'system.member.view', 'per_page', 10],
            'member old search' => ['members', 'system.member.view', 'search', 'Ada'],
            'member fixed ordering' => ['members', 'system.member.view', 'sorts', 'name'],
            'file old page size' => ['files', 'system.file.view', 'per_page', 10],
            'file old search' => ['files', 'system.file.view', 'search', 'cover'],
            'file old type' => ['files', 'system.file.view', 'type', 'image'],
            'file scalar types' => ['files', 'system.file.view', 'types', 'image'],
            'file duplicate types' => ['files', 'system.file.view', 'types', ['image', 'image']],
            'file keyed types' => ['files', 'system.file.view', 'types', [1 => 'image']],
            'file missing type' => ['files', 'system.file.view', 'types', ['']],
            'file invalid type' => ['files', 'system.file.view', 'types', ['archive']],
            'file fixed ordering' => ['files', 'system.file.view', 'sorts', 'id'],
            'dictionary item unknown sort' => ['dictionary-items', 'system.dictionary.view', 'sorts', 'type_code'],
            'configuration unknown sort' => ['system-configs', 'system.config.view', 'sorts', 'key,-code'],
            'login unknown sort' => ['login-logs', 'system.login-log.view', 'sorts', '-account'],
            'activity unknown sort' => ['activity-logs', 'system.activity-log.view', 'sorts', 'event'],
            'activity oversized page' => ['activity-logs', 'system.activity-log.view', 'page_size', 101],
            'activity reversed dates' => ['activity-logs', 'system.activity-log.view', 'created_at', ['2026-10-02', '2026-10-01']],
            'activity timestamp' => ['activity-logs', 'system.activity-log.view', 'created_at', ['2026-10-01 12:00:00', '2026-10-02']],
            'login reversed dates' => ['login-logs', 'system.login-log.view', 'created_at', ['2026-10-02', '2026-10-01']],
            'login relative date' => ['login-logs', 'system.login-log.view', 'created_at', ['yesterday', 'today']],
            'login malformed date' => ['login-logs', 'system.login-log.view', 'created_at', ["2026-\0-01", '2026-10-02']],
            'login missing end date' => ['login-logs', 'system.login-log.view', 'created_at', ['2026-10-02']],
        ];
    }

    public function test_unknown_query_keys_preserve_the_field_error_object(): void
    {
        $token = $this->managerTokenFor(['system.user.view']);
        foreach (['0', '%FF'] as $key) {
            $response = $this->getJson(ApiRouting::adminPath("/users?{$key}=x"), [
                'Authorization' => 'Bearer '.$token,
            ])->assertUnprocessable()->assertJsonValidationErrors('query');
            $this->assertIsObject(json_decode($response->getContent())->errors);
        }
    }

    public function test_dictionary_type_pagination_follows_keyword_and_multi_column_sorting(): void
    {
        $token = $this->managerTokenFor(['system.dictionary.view']);
        DictionaryType::factory()->count(4)->sequence(
            ['name' => 'Match B', 'sort' => 1],
            ['name' => 'Match A', 'sort' => 1],
            ['name' => 'Match C', 'sort' => 2],
            ['name' => 'Other', 'sort' => 3],
        )->create(['description' => null]);

        $this->getJson(ApiRouting::adminPath('/dictionary-types?keyword=Match&sorts=-sort,name&page_size=1&page=2'), [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.page', 2)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Match A');
    }

    public function test_activity_date_range_includes_both_utc_day_boundaries(): void
    {
        $token = $this->managerTokenFor(['system.activity-log.view']);
        foreach (['2026-09-30 23:59:59', '2026-10-01 00:00:00', '2026-10-01 23:59:59', '2026-10-02 00:00:00'] as $time) {
            activity('boundary')->createdAt(Carbon::parse($time, 'UTC'))->log($time);
        }

        $this->getJson(ApiRouting::adminPath('/activity-logs?log_name=boundary&created_at[]=2026-10-01&created_at[]=2026-10-01&sorts=created_at&page_size=100'), ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('meta.page_size', 100)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.description', '2026-10-01 00:00:00')
            ->assertJsonPath('data.1.description', '2026-10-01 23:59:59');
    }

    public function test_nullable_filters_accept_empty_values_and_valid_scalar_boundaries(): void
    {
        $token = $this->managerTokenFor(['system.activity-log.view', 'system.login-log.view', 'system.dictionary.view', 'system.config.view']);
        $headers = ['Authorization' => 'Bearer '.$token];

        foreach ([
            'activity-logs' => ['log_name' => str_repeat('a', 255), 'event' => '', 'subject_type' => '', 'subject_id' => 1, 'causer_id' => '', 'created_at' => '', 'sorts' => ''],
            'login-logs' => ['guard' => '', 'event' => '', 'account' => str_repeat('a', 255), 'subject_id' => '', 'successful' => 'false', 'ip_address' => '::1', 'created_at' => ''],
            'dictionary-types' => ['name' => str_repeat('a', 100), 'code' => '', 'keyword' => '', 'is_active' => 'true'],
            'dictionary-items' => ['dictionary_type_id' => 1, 'type_code' => str_repeat('a', 100), 'code' => '', 'name' => '', 'value' => '', 'keyword' => '', 'is_active' => 'false'],
            'system-configs' => ['key' => str_repeat('a', 150), 'name' => '', 'config_group' => '', 'type' => str_repeat('a', 30), 'keyword' => '', 'is_public' => 'true', 'is_active' => 'false'],
        ] as $path => $filters) {
            $this->getJson(ApiRouting::adminPath('/'.$path).'?'.http_build_query($filters), $headers)->assertOk();
        }
    }

    public function test_configuration_filter_accepts_the_full_valid_key_length(): void
    {
        $key = str_repeat('a', 150);
        $configuration = SystemConfig::factory()->create(['key' => $key]);
        $token = $this->managerTokenFor(['system.config.view']);

        $this->getJson(ApiRouting::path('/admin/system-configs').'?'.http_build_query(['key' => $key]), [
            'Authorization' => 'Bearer '.$token,
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $configuration->getKey());
    }
}
