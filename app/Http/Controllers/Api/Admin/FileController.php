<?php

namespace App\Http\Controllers\Api\Admin;

use App\Actions\Admin\DeleteFile;
use App\Actions\Admin\MoveFile;
use App\Actions\Admin\StoreFile;
use App\Http\Controllers\Controller;
use App\Http\Filters\FileFilter;
use App\Http\Requests\Admin\ListFileRequest;
use App\Http\Requests\Admin\StoreFileRequest;
use App\Http\Requests\Admin\UpdateFileRequest;
use App\Http\Resources\Admin\FileResource;
use App\Http\Resources\Admin\FileResourceCollection;
use App\Models\File;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class FileController extends Controller
{
    public function __construct(
        private StoreFile $storeFile,
        private DeleteFile $deleteFile,
    ) {}

    public function index(ListFileRequest $request): FileResourceCollection
    {
        $files = File::query()
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('deletion_token')
                ->orWhereNull('deletion_started_at')
                ->orWhere('deletion_started_at', '<=', now()->subMinutes(File::DELETION_CLAIM_TTL_MINUTES)))
            ->filter(FileFilter::class, $request->validated())
            ->paginate(...$request->pagination());

        return new FileResourceCollection($files);
    }

    /**
     * Upload a file.
     *
     * Omit type. The server detects the file type from the upload and checks allowed_types[] when supplied.
     */
    public function store(StoreFileRequest $request): FileResource
    {
        /** @var User $actor */
        $actor = $request->user('admin');
        /** @var UploadedFile $uploadedFile */
        $uploadedFile = $request->validated('file');
        $directoryId = $request->validated('directory_id');
        $file = $this->storeFile->handle(
            $uploadedFile,
            $actor,
            $directoryId === null ? null : (int) $directoryId,
            $request->validated('allowed_types'),
        );

        return FileResource::make($file);
    }

    public function update(File $file, UpdateFileRequest $request, MoveFile $moveFile): JsonResponse
    {
        $directoryId = $request->validated('directory_id');
        $moveFile->handle($file, $directoryId === null ? null : (int) $directoryId, $request->user('admin'));

        return $this->success(message: 'file moved');
    }

    public function destroy(File $file, Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user('admin');
        $this->deleteFile->handle($file, $actor);

        return $this->success(message: 'deleted');
    }
}
