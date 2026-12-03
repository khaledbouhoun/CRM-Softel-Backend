<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\EmployeeResource;
use App\Http\Responses\ApiResponse;
use App\Models\Employee;
use App\Services\AuditLogger;
use App\Services\EmployeeAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Employee accounts. Listing is open to every signed-in employee (filters
 * and assignment pickers need names); everything else needs
 * employees.manage. Accounts are deactivated, never deleted, so historical
 * ownership is preserved.
 */
class EmployeeController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EmployeeAuthService $auth,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $manage = $request->user()->hasPermission('employees.manage');

        $employees = Employee::query()
            ->when(! $manage || ! $request->boolean('include_inactive'), fn ($q) => $q->where('is_active', true))
            ->when($manage, fn ($q) => $q->withCount('tokens'))
            ->orderBy('name')
            ->get();

        return ApiResponse::collection($employees, EmployeeResource::class, 'Employees retrieved successfully.');
    }

    public function show(Employee $employee): JsonResponse
    {
        return ApiResponse::success(new EmployeeResource($employee->loadCount('tokens')), 'Employee retrieved successfully.');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules() + [
            'email' => ['required', 'string', 'email', 'max:191', Rule::unique('employees', 'email')],
            'password' => ['nullable', 'string', AuthController::passwordRule()],
            'send_password_reset' => ['sometimes', 'boolean'],
        ]);

        $employee = new Employee(collect($data)->except(['password', 'send_password_reset'])->all());
        $employee->save();

        if (! empty($data['password'])) {
            $this->auth->setPassword($employee, $data['password']);
        }

        $this->audit->record('employee.created', $employee, ['role' => $employee->role]);

        if ($request->boolean('send_password_reset')) {
            $this->auth->sendPasswordReset($employee->email, $request->user());
        }

        return ApiResponse::created(new EmployeeResource($employee->loadCount('tokens')), 'Employee created.');
    }

    public function update(Request $request, Employee $employee): JsonResponse
    {
        $data = $request->validate(array_map(fn ($r) => ['sometimes', ...$r], $this->rules()) + [
            'email' => ['sometimes', 'string', 'email', 'max:191', Rule::unique('employees', 'email')->ignore($employee->id)],
        ]);

        if (array_key_exists('role', $data) && $data['role'] !== Employee::ADMIN) {
            $this->assertNotLastAdmin($employee, 'remove the administrator role from');
        }
        if (array_key_exists('is_active', $data) && ! $data['is_active']) {
            $this->assertNotSelf($request, $employee);
            $this->assertNotLastAdmin($employee, 'deactivate');
        }

        $before = $employee->only(array_keys($data));
        $employee->fill($data)->save();

        if ($employee->wasChanged('is_active') && ! $employee->is_active) {
            $employee->tokens()->delete();
        }

        $changes = array_keys($employee->getChanges());
        $this->audit->record('employee.updated', $employee, [
            'changed' => array_values(array_diff($changes, ['updated_at'])),
            'role' => $employee->wasChanged('role') ? ['from' => $before['role'] ?? null, 'to' => $employee->role] : null,
        ]);

        return ApiResponse::success(new EmployeeResource($employee->loadCount('tokens')), 'Employee updated.');
    }

    public function activate(Employee $employee): JsonResponse
    {
        $employee->forceFill(['is_active' => true])->save();
        $this->audit->record('employee.activated', $employee);

        return ApiResponse::success(new EmployeeResource($employee->loadCount('tokens')), 'Employee activated.');
    }

    public function deactivate(Request $request, Employee $employee): JsonResponse
    {
        $this->assertNotSelf($request, $employee);
        $this->assertNotLastAdmin($employee, 'deactivate');

        $employee->forceFill(['is_active' => false])->save();
        $employee->tokens()->delete();
        $this->audit->record('employee.deactivated', $employee);

        return ApiResponse::success(new EmployeeResource($employee->loadCount('tokens')), 'Employee deactivated and signed out everywhere.');
    }

    public function revokeTokens(Employee $employee): JsonResponse
    {
        $count = $employee->tokens()->delete();
        $this->audit->record('employee.tokens_revoked', $employee, ['count' => $count]);

        return ApiResponse::success(['revoked' => $count], 'All sessions of this employee have been signed out.');
    }

    public function sendPasswordReset(Request $request, Employee $employee): JsonResponse
    {
        if (! $employee->is_active) {
            throw new BusinessRuleException('Activate the account first.', 'ACCOUNT_DISABLED', [], 422);
        }

        $this->auth->sendPasswordReset($employee->email, $request->user());

        return ApiResponse::success(null, 'A reset code has been e-mailed to '.$employee->email.'.');
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'role' => ['required', Rule::in(Employee::ROLES)],
            'job_title' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'can_view_all_records' => ['nullable', 'boolean'],
            'is_active' => ['boolean'],
        ];
    }

    private function assertNotSelf(Request $request, Employee $employee): void
    {
        if ($request->user()->id === $employee->id) {
            throw new BusinessRuleException('You cannot deactivate your own account.', 'FORBIDDEN', [], 422);
        }
    }

    private function assertNotLastAdmin(Employee $employee, string $verb): void
    {
        $otherAdmins = Employee::query()->where('role', Employee::ADMIN)->where('is_active', true)->whereKeyNot($employee->id)->exists();

        if ($employee->role === Employee::ADMIN && ! $otherAdmins) {
            throw new BusinessRuleException("You cannot {$verb} the last active administrator.", 'LAST_ADMIN', [], 422);
        }
    }
}
