<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeePackage;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FeePackageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = FeePackage::query()->orderBy('program_days');

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        $packages = $query->get();

        return response()->json([
            'data' => $packages->map(fn (FeePackage $p) => $this->payload($p)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        if ($this->daysTaken((int) $data['program_days'])) {
            return response()->json(['message' => 'An active plan with these days already exists.'], 422);
        }

        $package = FeePackage::query()->create([
            'name' => $data['name'],
            'program_days' => (int) $data['program_days'],
            'amount' => $data['amount'],
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? 'active',
        ]);

        Audit::log('fee_package.create', 'billing', 'fee_package', $package->id, $package->name);

        return response()->json([
            'message' => 'Fee plan created',
            'data' => $this->payload($package),
        ], 201);
    }

    public function update(Request $request, FeePackage $feePackage): JsonResponse
    {
        $data = $this->validated($request, $feePackage->id);

        if ($this->daysTaken((int) $data['program_days'], $feePackage->id)) {
            return response()->json(['message' => 'An active plan with these days already exists.'], 422);
        }

        $feePackage->update([
            'name' => $data['name'],
            'program_days' => (int) $data['program_days'],
            'amount' => $data['amount'],
            'description' => $data['description'] ?? null,
            'status' => $data['status'] ?? $feePackage->status,
        ]);

        Audit::log('fee_package.update', 'billing', 'fee_package', $feePackage->id, $feePackage->name);

        return response()->json([
            'message' => 'Fee plan updated',
            'data' => $this->payload($feePackage->fresh()),
        ]);
    }

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'program_days' => ['required', 'integer', 'min:1', 'max:730'],
            'amount' => ['required', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);
    }

    private function daysTaken(int $days, ?int $ignoreId = null): bool
    {
        $query = FeePackage::query()
            ->where('program_days', $days)
            ->where('status', 'active');

        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }

    private function payload(FeePackage $package): array
    {
        return [
            'id' => $package->id,
            'name' => $package->name,
            'program_days' => $package->program_days,
            'amount' => (float) $package->amount,
            'description' => $package->description,
            'status' => $package->status,
        ];
    }
}
