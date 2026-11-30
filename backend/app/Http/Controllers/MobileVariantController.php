<?php

namespace App\Http\Controllers;

use App\Services\MobileVariantImages;
use App\Services\MobileVariantRunService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MobileVariantController extends Controller
{
    public function __construct(private MobileVariantRunService $service) {}

    public function start(Request $request): JsonResponse
    {
        try {
            return response()->json(['data' => $this->service->start($request->all())]);
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => 'Input varian tidak valid.',
                'errors' => $exception->errors(),
            ], 422);
        }
    }

    public function uploadAsset(Request $request, MobileVariantImages $images): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'request_key' => ['required', 'uuid'],
            'image' => ['required', 'file'],
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => 'Unggahan gambar varian tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $input = $validator->validated();

        return response()->json(['data' => $images->store($input['image'], $input['request_key'])], 201);
    }

    public function show(string $runId): JsonResponse
    {
        return response()->json(['data' => $this->service->show($runId)]);
    }

    public function source(string $productId): JsonResponse
    {
        return response()->json(['data' => $this->service->source($productId)]);
    }
}
