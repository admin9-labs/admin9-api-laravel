<?php

namespace Tests\Feature;

use App\Support\ApiRouting;
use GuzzleHttp\Psr7\MultipartStream;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\InteractsWithAdminRbac;
use Tests\TestCase;

class FileUploadMultipartTest extends TestCase
{
    use InteractsWithAdminRbac;
    use LazilyRefreshDatabase;

    public function test_documented_multipart_type_fields_allow_uploads_and_bare_repeated_names_return_422(): void
    {
        $cgi = getenv('PHP_CGI_BINARY') ?: (new ExecutableFinder)->find('php-cgi');
        if ($cgi === null) {
            $this->markTestSkipped('Set PHP_CGI_BINARY to test multipart parsing with php-cgi.');
        }

        Storage::fake('public');
        $headers = ['Authorization' => 'Bearer '.$this->managerTokenFor(['system.file.create']), 'Accept' => 'application/json'];
        $path = ApiRouting::adminPath('/files');
        $document = File::json(base_path('docs/admin-api.json'));
        $ref = $document['paths'][$path]['post']['requestBody']['content']['multipart/form-data']['schema']['$ref'];
        $fields = $document['components']['schemas'][basename($ref)]['properties'];
        $name = collect($fields)->keys()->sole(fn (string $key): bool => str_starts_with($key, 'allowed_types'));

        $documented = $this->parseUpload($cgi, $name);
        $this->post($path, $documented, $headers)->assertOk()->assertJsonPath('data.type', 'image');
        $this->assertSame(['image', 'video'], $documented['allowed_types']);

        $bare = $this->parseUpload($cgi, 'allowed_types');
        $this->assertSame('video', $bare['allowed_types']);
        $this->post($path, $bare, $headers)->assertUnprocessable()->assertJsonValidationErrors('allowed_types');
        $this->assertDatabaseCount('files', 1);
    }

    /** @return array{file: UploadedFile, allowed_types: string|list<string>} */
    private function parseUpload(string $cgi, string $name): array
    {
        $image = UploadedFile::fake()->image('cover.png');
        $body = new MultipartStream([
            ['name' => $name, 'contents' => 'image'],
            ['name' => $name, 'contents' => 'video'],
            ['name' => 'file', 'filename' => 'cover.png', 'contents' => $image->get()],
        ]);
        $script = tmpfile();
        fwrite($script, <<<'CGI'
<?php
echo json_encode([$_POST, hash_file('sha256', $_FILES['file']['tmp_name'])], JSON_THROW_ON_ERROR);
CGI);
        fflush($script);
        $process = new Process([$cgi, '-n'], base_path(), [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => stream_get_meta_data($script)['uri'],
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'multipart/form-data; boundary='.$body->getBoundary(),
            'CONTENT_LENGTH' => (string) $body->getSize(),
        ], (string) $body, 10);
        $json = Str::after($process->mustRun()->getOutput(), "\r\n\r\n");
        [$fields, $digest] = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(hash('sha256', $image->get()), $digest);

        return $fields + ['file' => $image];
    }
}
