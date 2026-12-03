<?php

namespace App\Http\Controllers;

use App\Models\OfflineReading;
use App\Services\OfflineReadingService;
use App\Support\SwapPrompts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The phone's side of offline readings (OfflineReadingService): the round's meter list to keep, and readings
 * sent once the signal is back. JSON only; the reading screen's script calls these.
 */
class OfflineReadingController extends Controller
{
    public function round(Request $request, OfflineReadingService $offline): JsonResponse
    {
        return response()->json($offline->round($request->user()), headers: ['Cache-Control' => 'no-store']);
    }

    public function store(Request $request, OfflineReadingService $offline): JsonResponse
    {
        $data = $request->validate([
            'uuid' => ['required', 'uuid'],
            'connection_id' => ['required', 'integer', 'min:1'],
            'installation_id' => ['required', 'integer', 'min:1'],
            // As typed: up to four decimals, never rounded.
            'reading' => ['required', 'string', 'regex:/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/'],
            'read_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'confirmed_high_use' => ['required', 'boolean'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            // "Did you mean ...?" asked on the phone, and the figure typed then (App\Support\SwapPrompts).
            'swap_typed' => ['nullable', 'required_with:swap_suggested', 'string', 'regex:/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/'],
            'swap_suggested' => ['nullable', 'required_with:swap_typed', 'string', 'regex:/\A[0-9]{1,8}(?:\.[0-9]{1,4})?\z/'],
        ], ['reading.regex' => 'The reading must be a number with at most four decimals.']);

        $saved = $offline->receive($request->user(), [
            'uuid' => strtolower($data['uuid']),
            'connection_id' => (int) $data['connection_id'],
            'installation_id' => (int) $data['installation_id'],
            'reading' => $data['reading'],
            'read_at' => $data['read_at'],
            'notes' => $data['notes'] ?? null,
            'confirmed_high_use' => (bool) $data['confirmed_high_use'],
        ], $request->file('photo'));

        if (filled($data['swap_suggested'] ?? null)) {
            SwapPrompts::record((int) $request->user()->id, (int) $data['connection_id'], (int) $data['installation_id'], 'offline',
                (string) $data['swap_typed'], (string) $data['swap_suggested'], $data['reading'],
                meterReadingId: $saved->meter_reading_id, offlineReadingId: $saved->id);
        }

        return response()->json([
            'uuid' => $saved->uuid,
            'status' => $saved->status,
            // What the agent's phone says about it: saved, or waiting for the office and why.
            'message' => $saved->status === OfflineReading::SAVED
                ? 'Saved.'
                : 'The office will check this reading: '.$saved->held_reason,
        ]);
    }
}
