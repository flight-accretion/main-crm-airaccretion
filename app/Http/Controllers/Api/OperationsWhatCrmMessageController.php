<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WhatsApp\OperationsMessageIngestionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class OperationsWhatCrmMessageController extends Controller
{
    public function store(
        Request $request,
        OperationsMessageIngestionService $service
    ) {
        $payload = $request->all();

        $validator = Validator::make($payload, [
            'number' => ['required', 'string', 'max:50'],
            'name' => ['nullable', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:4096'],
            'message_id' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid Operations WhatsApp payload.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $result = $service->incoming([
                'number' => $payload['number'],
                'name' => $payload['name'] ?? null,
                'message' => $payload['message'],
                'message_id' => $payload['message_id'] ?? null,
                'direction' => 'incoming',
                'message_type' => 'text',
                'message_at' => now()->toIso8601String(),
            ]);

            return response()->json(
                $result,
                $result['duplicate'] ? 200 : 201
            );
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Operations WhatsApp webhook failed', [
                'exception_type' => get_class($e),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to process message.',
            ], 500);
        }
    }
}
