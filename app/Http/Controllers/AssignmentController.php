<?php

namespace App\Http\Controllers;

use App\Support\PaginationLimit;
use App\Models\AuditLog;
use App\Services\AssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssignmentController extends Controller
{
    public function __construct(
        protected AssignmentService $assignmentService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search');
        $perPage = PaginationLimit::fromRequest($request);
        $status = $request->query('status');

        $assignments = $this->assignmentService->getAllAssignments($search, $perPage, $status);
        return response()->json($assignments, 200);
    }

    public function store(Request $request): JsonResponse
    {
        $validatedData = $request->validate([
            'user_id' => ['required', 'exists:users,id', Rule::unique('assignments', 'user_id')->whereNull('deleted_at')->where('is_active', true)],
            'shift_id' => ['required', Rule::exists('shifts', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'vehicle_id' => ['required', Rule::exists('vehicles', 'id')->whereIn('status', ['active', 'maintenance'])->whereNull('deleted_at')],
            'is_active' => 'sometimes|boolean',
        ]);

        $this->assignmentService->validateAssignmentAvailability($validatedData);

        $assignment = $this->assignmentService->createAssignment($validatedData);
        AuditLog::record('assignment.created', $assignment, [], $assignment->toArray());
        return response()->json($assignment, 201);
    }

    public function show(int $assignmentId): JsonResponse
    {
        $assignment = $this->assignmentService->getAssignmentById($assignmentId);
        return response()->json($assignment, 200);
    }

    public function update(Request $request, int $assignmentId): JsonResponse
    {
        $validatedData = $request->validate([
            'shift_id' => ['required', Rule::exists('shifts', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'vehicle_id' => ['required', Rule::exists('vehicles', 'id')->whereIn('status', ['active', 'maintenance'])->whereNull('deleted_at')],
            'is_active' => 'sometimes|boolean',
        ], [
            'shift_id.exists' => 'El horario seleccionado no es válido.',
            'vehicle_id.exists' => 'El vehículo seleccionado no existe.'
        ]);

        $currentAssignment = $this->assignmentService->getAssignmentById($assignmentId);
        $this->assignmentService->validateAssignmentAvailability(['user_id' => $currentAssignment->user_id, ...$validatedData], $assignmentId);
        $beforeState = $currentAssignment->toArray();
        $updatedAssignment = $this->assignmentService->updateAssignment($assignmentId, $validatedData);
        AuditLog::record('assignment.updated', $updatedAssignment, $beforeState, $updatedAssignment->toArray());
        return response()->json($updatedAssignment, 200);
    }

    public function destroy(int $assignmentId): JsonResponse
    {
        $beforeState = $this->assignmentService->getAssignmentById($assignmentId)->toArray();
        $this->assignmentService->deleteAssignment($assignmentId);
        AuditLog::record('assignment.deleted', $assignmentId, $beforeState);
        return response()->json(null, 204);
    }

    public function toggleStatus(int $assignmentId): JsonResponse
    {
        $beforeState = $this->assignmentService->getAssignmentById($assignmentId)->toArray();
        $updatedAssignment = $this->assignmentService->toggleStatus($assignmentId);
        AuditLog::record('assignment.status_toggled', $updatedAssignment, $beforeState, $updatedAssignment->toArray());
        return response()->json($updatedAssignment, 200);
    }
}
