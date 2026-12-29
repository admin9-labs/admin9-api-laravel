<?php

namespace Tests\Integration\MySql;

use App\Models\File;
use App\Models\FileDirectory;
use App\Support\ApiRouting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\Support\MySqlConcurrencyDatabaseGuard;
use Tests\Support\RunsConcurrentMySqlRequests;
use Tests\TestCase;

#[Group('mysql-concurrency')]
class FileDirectoryConcurrencyTest extends TestCase
{
    use InteractsWithAdminRbac, RunsConcurrentMySqlRequests;

    protected function setUp(): void
    {
        parent::setUp();
        MySqlConcurrencyDatabaseGuard::assertSafe();
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
        Storage::fake('public');
    }

    #[DataProvider('writeProvider')]
    public function test_directory_deletion_serializes_with_uploads_and_moves(string $operation): void
    {
        $token = $this->managerTokenFor(['system.file.create', 'system.file.update', 'system.file.delete']);
        for ($round = 0; $round < 3; $round++) {
            $directory = FileDirectory::factory()->create();
            $file = File::factory()->create();
            $upload = UploadedFile::fake()->image('cover.png');
            $write = $operation === 'move'
                ? ['method' => 'PATCH', 'path' => '/admin/files/'.$file->id, 'payload' => ['directory_id' => $directory->id], 'token' => $token]
                : ['method' => 'POST', 'path' => '/admin/files', 'payload' => ['directory_id' => $directory->id, 'allowed_types' => ['image']], 'upload' => $upload->getPathname(), 'token' => $token];
            [$deleted, $written] = $this->raceRequests($directory, [
                ['method' => 'DELETE', 'path' => '/admin/file-directories/'.$directory->id, 'payload' => [], 'token' => $token],
                $write,
            ]);

            if ($written['status'] === 200) {
                $this->assertSame(409, $deleted['status']);
                $this->assertModelExists($directory);
                $this->assertSame(1, File::query()->where('directory_id', $directory->id)->count());
            } else {
                $this->assertSame(422, $written['status']);
                $this->assertArrayHasKey('directory_id', $written['body']['errors']);
                $this->assertSame(200, $deleted['status']);
                $this->assertModelMissing($directory);
                $this->assertSame(0, File::query()->where('directory_id', $directory->id)->count());
            }
        }
    }

    public static function writeProvider(): array
    {
        return [['upload'], ['move']];
    }

    public function test_only_file_ids_can_move_and_delete_files_even_with_case_insensitive_path_comparison(): void
    {
        $token = $this->managerTokenFor(['system.file.update', 'system.file.delete']);
        $headers = ['Authorization' => 'Bearer '.$token];
        $directory = FileDirectory::factory()->create();
        $file = File::factory()->create(['path' => 'files/CaseSensitive.png']);
        Storage::disk('public')->put($file->path, 'bytes');
        $differentCase = Storage::disk('public')->url('files/casesensitive.png');
        $this->assertTrue(File::query()->where('path', 'files/casesensitive.png')->exists());

        $this->putJson(ApiRouting::path('/admin/files/by-url'), ['url' => $differentCase, 'directory_id' => $directory->id], $headers)->assertNotFound();
        $this->deleteJson(ApiRouting::path('/admin/files/by-url'), ['url' => $differentCase], $headers)->assertNotFound();
        $this->assertNull($file->refresh()->directory_id);
        Storage::disk('public')->assertExists($file->path);

        $endpoint = ApiRouting::path('/admin/files/'.$file->id);
        $this->patchJson($endpoint, ['directory_id' => $directory->id], $headers)->assertOk();
        $this->assertSame($directory->id, $file->refresh()->directory_id);
        $this->assertSame('files/CaseSensitive.png', $file->path);
        $this->deleteJson($endpoint, [], $headers)->assertOk();
        $this->assertModelMissing($file);
        Storage::disk('public')->assertMissing($file->path);
    }
}
