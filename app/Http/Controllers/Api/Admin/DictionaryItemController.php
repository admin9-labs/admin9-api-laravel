<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Filters\DictionaryItemFilter;
use App\Http\Requests\Admin\ListDictionaryItemsRequest;
use App\Http\Requests\Admin\StoreDictionaryItemRequest;
use App\Http\Requests\Admin\UpdateDictionaryItemRequest;
use App\Http\Resources\Admin\DictionaryItemResource;
use App\Http\Resources\Admin\DictionaryItemResourceCollection;
use App\Models\DictionaryItem;
use App\Models\DictionaryType;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

class DictionaryItemController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(ListDictionaryItemsRequest $request): DictionaryItemResourceCollection
    {
        return new DictionaryItemResourceCollection(
            DictionaryItem::query()
                ->with('type')
                ->filter(DictionaryItemFilter::class, $request->validated())
                ->ordered()
                ->paginate(...$request->pagination())
        );
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreDictionaryItemRequest $request): DictionaryItemResource
    {
        $data = $this->validatedAttributes($request);
        $dictionaryItem = DB::transaction(function () use ($data): DictionaryItem {
            $this->lockDictionaryType((int) $data['dictionary_type_id']);
            $this->validateUniqueCode($data['dictionary_type_id'], $data['code']);

            return DictionaryItem::query()->create($data);
        }, attempts: 3);

        return DictionaryItemResource::make($dictionaryItem->load('type'));
    }

    /**
     * Display the specified resource.
     */
    public function show(DictionaryItem $dictionaryItem): DictionaryItemResource
    {
        return DictionaryItemResource::make($dictionaryItem->load('type'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateDictionaryItemRequest $request, DictionaryItem $dictionaryItem): DictionaryItemResource
    {
        $data = $this->validatedAttributes($request);
        $dictionaryItem = DB::transaction(function () use ($data, $dictionaryItem): DictionaryItem {
            $dictionaryItem = DictionaryItem::query()->lockForUpdate()->findOrFail($dictionaryItem->getKey());
            $typeId = (int) ($data['dictionary_type_id'] ?? $dictionaryItem->dictionary_type_id);
            $this->lockDictionaryType($typeId);
            $this->validateUniqueCode($typeId, $data['code'] ?? $dictionaryItem->code, $dictionaryItem);
            $dictionaryItem->update($data);

            return $dictionaryItem;
        }, attempts: 3);

        return DictionaryItemResource::make($dictionaryItem->refresh()->load('type'));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(DictionaryItem $dictionaryItem): JsonResponse
    {
        DB::transaction(function () use ($dictionaryItem): void {
            DictionaryItem::query()->lockForUpdate()->findOrFail($dictionaryItem->getKey())->delete();
        }, attempts: 3);

        return $this->success(message: 'deleted');
    }

    /** @return array<string, mixed> */
    private function validatedAttributes(StoreDictionaryItemRequest|UpdateDictionaryItemRequest $request): array
    {
        $data = $request->validated();

        // Laravel decodes both objects and lists as arrays. Recover only the validated JSON field.
        if (is_array($data['meta'] ?? null) && $request->isJson() && $request->json()->has('meta')) {
            try {
                $data['meta'] = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR)->meta;
            } catch (JsonException) {
                throw ValidationException::withMessages(['meta' => [__('validation.json', ['attribute' => 'meta'])]]);
            }
        }

        return $data;
    }

    private function lockDictionaryType(int $id): void
    {
        if (! DictionaryType::query()->lockForUpdate()->find($id)) {
            throw ValidationException::withMessages([
                'dictionary_type_id' => [__('validation.exists', ['attribute' => 'dictionary type id'])],
            ]);
        }
    }

    private function validateUniqueCode(int $typeId, string $code, ?DictionaryItem $item = null): void
    {
        Validator::make(['code' => $code], [
            'code' => [Rule::unique(DictionaryItem::class, 'code')->where('dictionary_type_id', $typeId)->ignore($item)],
        ])->validate();
    }
}
