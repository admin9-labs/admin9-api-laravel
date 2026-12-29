<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileDirectory;
use App\Support\ApiRouting;
use App\Support\FileUploadPolicy;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class AdminFileDirectoryManagementTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    private const PERMISSIONS = ['system.file.view', 'system.file.create', 'system.file.update', 'system.file.delete'];

    public function test_directories_have_two_levels_and_names_are_unique_within_each_parent(): void
    {
        $headers = $this->headersFor(self::PERMISSIONS);
        $root = $this->postJson(ApiRouting::path('/admin/file-directories'), ['name' => '  Photos  '], $headers)
            ->assertOk()->assertJsonPath('data.name', 'Photos')->assertJsonPath('data.parent_id', null);
        $rootId = $root->json('data.id');
        $childId = $this->postJson(ApiRouting::path('/admin/file-directories'), ['name' => 'News', 'parent_id' => $rootId], $headers)
            ->assertOk()->json('data.id');
        $this->postJson(ApiRouting::path('/admin/file-directories'), ['name' => 'News', 'parent_id' => $rootId], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson(ApiRouting::path('/admin/file-directories'), ['name' => 'News'], $headers)->assertOk();
        $this->postJson(ApiRouting::path('/admin/file-directories'), ['name' => 'Third', 'parent_id' => $childId], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->getJson(ApiRouting::path('/admin/file-directories'), $headers)->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_directory_deleted_after_binding_returns_404_without_a_second_audit(): void
    {
        $headers = $this->headersFor(['system.file.delete']);
        $directory = FileDirectory::factory()->create();
        Event::listen('eloquent.retrieved: '.FileDirectory::class, static function () use ($directory): void {
            $directory->delete();
        });

        $this->deleteJson(ApiRouting::adminPath('/file-directories/'.$directory->id), [], $headers)
            ->assertNotFound();

        $this->assertModelMissing($directory);
        $this->assertSame(0, Activity::query()->where('event', 'file_directory_deleted')->count());
    }

    public function test_nonempty_directories_are_rejected_and_empty_directories_can_be_deleted(): void
    {
        $headers = $this->headersFor(self::PERMISSIONS);
        $root = FileDirectory::factory()->create();
        $child = FileDirectory::factory()->childOf($root)->create();
        $this->deleteJson(ApiRouting::path('/admin/file-directories/'.$root->id), [], $headers)
            ->assertConflict()->assertJsonPath('error_code', 'file_directory_not_empty');
        $file = File::factory()->create(['directory_id' => $child->id]);
        $this->deleteJson(ApiRouting::path('/admin/file-directories/'.$child->id), [], $headers)->assertConflict();
        $file->delete();
        $this->deleteJson(ApiRouting::path('/admin/file-directories/'.$child->id), [], $headers)->assertOk();
        $this->deleteJson(ApiRouting::path('/admin/file-directories/'.$root->id), [], $headers)->assertOk();
    }

    public function test_directory_and_multiple_type_filters_apply_before_pagination(): void
    {
        $headers = $this->headersFor(['system.file.view']);
        $directory = FileDirectory::factory()->create();
        File::factory()->count(3)->create(['type' => 'image', 'directory_id' => $directory->id]);
        File::factory()->create(['type' => 'video', 'directory_id' => $directory->id]);
        File::factory()->create(['type' => 'audio', 'directory_id' => $directory->id]);
        $ungrouped = File::factory()->create(['type' => 'image']);
        $this->getJson(ApiRouting::path('/admin/files').'?'.http_build_query([
            'directory_id' => $directory->id, 'types' => ['image', 'video'], 'page_size' => 2, 'page' => 2,
        ]), $headers)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 4)->assertJsonPath('meta.page', 2)
            ->assertJsonPath('data.0.directory_id', $directory->id);
        $this->getJson(ApiRouting::path('/admin/files').'?ungrouped=true', $headers)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ungrouped->id);
        $this->getJson(ApiRouting::path('/admin/files').'?type=image&types[]=video', $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->getJson(ApiRouting::path('/admin/files').'?ungrouped=true&directory_id='.$directory->id, $headers)->assertUnprocessable();
        $this->getJson(ApiRouting::path('/admin/files').'?types[]=archive', $headers)->assertUnprocessable();
    }

    public function test_uploads_persist_the_destination_and_enforce_allowed_types_server_side(): void
    {
        Storage::fake('public');
        $headers = $this->headersFor(['system.file.create']);
        $directory = FileDirectory::factory()->create();
        $this->post(ApiRouting::path('/admin/files'), [
            'file' => UploadedFile::fake()->image('cover.png'), 'directory_id' => $directory->id, 'allowed_types' => ['video', 'image'],
        ], $headers + ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.directory_id', $directory->id);
        $this->post(ApiRouting::path('/admin/files'), [
            'file' => UploadedFile::fake()->image('blocked.png'), 'allowed_types' => ['video'],
        ], $headers + ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post(ApiRouting::path('/admin/files'), [
            'file' => UploadedFile::fake()->image('missing.png'), 'directory_id' => 999999,
        ], $headers + ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('directory_id');
        $this->assertDatabaseCount('files', 1);
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }

    public function test_upload_inspects_the_file_and_reads_the_destination_once(): void
    {
        Storage::fake('public');
        $headers = $this->headersFor(['system.file.create']);
        $directory = FileDirectory::factory()->create();
        $this->partialMock(FileUploadPolicy::class)->shouldReceive('inspect')->once()->passthru();

        DB::enableQueryLog();
        try {
            $this->post(ApiRouting::path('/admin/files'), [
                'file' => UploadedFile::fake()->image('cover.png'),
                'directory_id' => (string) $directory->id,
                'allowed_types' => ['image'],
            ], $headers + ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('data.directory_id', $directory->id);

            $this->assertCount(1, array_filter(
                DB::getQueryLog(),
                static fn (array $query): bool => str_contains($query['query'], 'file_directories'),
            ));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    #[DataProvider('invalidAllowedTypes')]
    public function test_upload_rejects_malformed_type_constraints_with_422_before_inspection(mixed $allowedTypes, string $field): void
    {
        Storage::fake('public');
        $headers = $this->headersFor(['system.file.create']);
        $this->partialMock(FileUploadPolicy::class)->shouldNotReceive('inspect');

        $this->post(ApiRouting::path('/admin/files'), [
            'file' => UploadedFile::fake()->image('cover.png'),
            'allowed_types' => $allowedTypes,
        ], $headers + ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('files', 0);
    }

    public static function invalidAllowedTypes(): array
    {
        return [
            'string' => ['image', 'allowed_types'],
            'empty' => [[], 'allowed_types'],
            'non-list' => [['type' => 'image'], 'allowed_types'],
            'duplicate' => [['image', 'image'], 'allowed_types.0'],
            'unknown' => [['archive'], 'allowed_types.0'],
        ];
    }

    public function test_files_can_move_by_id_without_changing_their_storage_path_or_public_url(): void
    {
        Storage::fake('public');
        $headers = $this->headersFor(['system.file.view', 'system.file.update']);
        $directory = FileDirectory::factory()->create();
        $file = File::factory()->create();
        $path = $file->path;
        Storage::disk('public')->put($path, 'original');
        $url = Storage::disk('public')->url($path);
        $this->patchJson(ApiRouting::path('/admin/files/'.$file->id), ['directory_id' => $directory->id], $headers)->assertOk();
        $this->assertSame($directory->id, $file->refresh()->directory_id);
        $this->getJson(ApiRouting::path('/admin/files'), $headers)->assertOk()->assertJsonPath('data.0.url', $url);
        $this->patchJson(ApiRouting::path('/admin/files/'.$file->id), ['directory_id' => null], $headers)->assertOk();
        $this->assertNull($file->refresh()->directory_id);
        $this->assertSame($path, $file->path);
        $this->assertSame('original', Storage::disk('public')->get($path));
        $audits = Activity::query()->where('event', 'file_moved')->orderBy('id')->get();
        $this->assertCount(2, $audits);
        $this->assertNull($audits[0]->properties['previous_directory_id']);
        $this->assertSame($directory->id, $audits[0]->properties['directory_id']);
        $this->assertSame($directory->id, $audits[1]->properties['previous_directory_id']);
        $this->assertNull($audits[1]->properties['directory_id']);
        $this->patchJson(ApiRouting::path('/admin/files/'.$file->id), [], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('directory_id');
        $this->patchJson(ApiRouting::path('/admin/files/'.$file->id), ['directory_id' => 999999], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('directory_id');
    }

    public function test_moving_pending_failed_and_deleting_files_returns_409_without_changing_directories(): void
    {
        $headers = $this->headersFor(['system.file.update']);
        $directory = FileDirectory::factory()->create();
        foreach ([['status' => 'pending'], ['status' => 'failed'], ['deletion_token' => fake()->uuid()]] as $attributes) {
            $file = File::factory()->create(['directory_id' => $directory->id, ...$attributes]);
            $this->patchJson(ApiRouting::path('/admin/files/'.$file->id), ['directory_id' => null], $headers)
                ->assertConflict()
                ->assertJsonPath('code', 409)
                ->assertJsonPath('message', 'Only ready files without a pending deletion can be moved.')
                ->assertJsonCount(0, 'errors');
            $this->assertSame($directory->id, $file->refresh()->directory_id);
        }
        $this->assertSame(0, Activity::query()->where('event', 'file_moved')->count());
    }

    public function test_retired_url_operations_return_404_without_touching_metadata_bytes_or_audits(): void
    {
        Storage::fake('public');
        $headers = $this->headersFor(['system.file.update', 'system.file.delete']);
        $directory = FileDirectory::factory()->create();
        $file = File::factory()->create();
        Storage::disk('public')->put($file->path, 'test');
        $url = Storage::disk('public')->url($file->path);
        $endpoint = ApiRouting::path('/admin/files/by-url');
        $this->putJson($endpoint, ['url' => $url, 'directory_id' => $directory->id], $headers)->assertNotFound();
        $this->deleteJson($endpoint.'?'.http_build_query(['url' => $url]), [], $headers)->assertNotFound();
        $this->assertNull($file->refresh()->directory_id);
        $this->assertNull($file->deletion_token);
        $this->assertSame('test', Storage::disk('public')->get($file->path));
        $this->assertSame(0, Activity::query()->whereIn('event', ['file_moved', 'file_deleted'])->count());
    }

    #[DataProvider('protectedEndpointProvider')]
    public function test_file_and_directory_operations_require_their_own_permissions(string $method, string $path, array $body): void
    {
        FileDirectory::factory()->create(['id' => 1]);
        File::factory()->create(['id' => 1]);
        $headers = $this->headersFor(['system.file.view']);
        $this->json($method, ApiRouting::path($path), $body)->assertUnauthorized();
        $this->json($method, ApiRouting::path($path), $body, $headers)->assertForbidden();
    }

    public static function protectedEndpointProvider(): array
    {
        return [
            ['POST', '/admin/file-directories', ['name' => 'Blocked']],
            ['DELETE', '/admin/file-directories/1', []],
            ['PATCH', '/admin/files/1', ['directory_id' => null]],
            ['DELETE', '/admin/files/1', []],
        ];
    }

    private function headersFor(array $permissions): array
    {
        return ['Authorization' => 'Bearer '.$this->managerTokenFor($permissions)];
    }
}
