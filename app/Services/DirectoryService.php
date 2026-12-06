<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\BusinessRuleException;
use App\Models\Department;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;

/**
 * Departments, suppliers, expense categories and users: the rules shared by the website and the
 * API. Records with history are deactivated instead of deleted.
 */
class DirectoryService
{
    public const DEPARTMENT_FIELDS = ['name', 'code', 'city', 'contact_person', 'phone', 'notes', 'is_active'];

    public const SUPPLIER_FIELDS = ['name', 'contact_person', 'phone', 'ntn', 'address', 'is_active'];

    public function saveDepartment(?Department $department, array $data): Department
    {
        $department ??= new Department(['is_active' => true]);
        $department->fill(Arr::only($data, self::DEPARTMENT_FIELDS))->save();

        return $department;
    }

    /** @return 'deleted'|'deactivated' */
    public function deleteDepartment(Department $department): string
    {
        if ($department->ledgerEntries()->exists() || $department->cheques()->withTrashed()->exists() || $department->payments()->withTrashed()->exists()
            || User::where('department_id', $department->id)->exists()) {
            $department->update(['is_active' => false]);

            return 'deactivated';
        }
        $department->delete();

        return 'deleted';
    }

    public function saveSupplier(?Supplier $supplier, array $data): Supplier
    {
        $supplier ??= new Supplier(['is_active' => true]);
        $supplier->fill(Arr::only($data, self::SUPPLIER_FIELDS))->save();

        return $supplier;
    }

    /** @return 'deleted'|'deactivated' */
    public function deleteSupplier(Supplier $supplier): string
    {
        if ($supplier->ledgerEntries()->exists() || $supplier->payments()->withTrashed()->exists() || $supplier->supplierPayments()->withTrashed()->exists()) {
            $supplier->update(['is_active' => false]);

            return 'deactivated';
        }
        $supplier->delete();

        return 'deleted';
    }

    public function saveCategory(?ExpenseCategory $category, array $data): ExpenseCategory
    {
        $category ??= new ExpenseCategory(['is_active' => true]);
        $category->fill(Arr::only($data, ['name', 'is_active']))->save();

        return $category;
    }

    public function saveTax(?\App\Models\Tax $tax, array $data): \App\Models\Tax
    {
        $tax ??= new \App\Models\Tax(['is_active' => true]);
        $tax->fill(Arr::only($data, ['name', 'rate', 'is_active']));
        $tax->rate = filled($tax->rate) ? $tax->rate : null;
        $tax->name = trim((string) $tax->name);
        $tax->save();

        return $tax;
    }

    /** A tax that was paid on any payment is turned off, not deleted. @return 'deleted'|'deactivated' */
    public function deleteTax(\App\Models\Tax $tax): string
    {
        if ($tax->paymentTaxes()->exists()) {
            $tax->update(['is_active' => false]);

            return 'deactivated';
        }
        $tax->delete();

        return 'deleted';
    }

    /** @return 'deleted'|'deactivated' */
    public function deleteCategory(ExpenseCategory $category): string
    {
        if ($category->expenses()->exists()) {
            $category->update(['is_active' => false]);

            return 'deactivated';
        }
        try {
            $category->delete();

            return 'deleted';
        } catch (QueryException) {
            $category->update(['is_active' => false]); // still referenced by deleted (history) records

            return 'deactivated';
        }
    }

    /**
     * Create / update an administrator, agent or department login. Nobody can demote or deactivate
     * themselves; every agent gets a cash in hand. An empty password keeps the current one.
     * A department login belongs to exactly one department, and a department has one login; an
     * administrator or agent can't be turned into a department login (or back): make a new one.
     */
    public function saveUser(?User $user, array $data, User $by): User
    {
        $data = Arr::only($data, ['name', 'email', 'phone', 'role', 'department_id', 'is_active', 'password']);
        $role = $data['role'] ?? $user?->role->value;

        if ($user?->id === $by->id && ($role !== 'admin' || ! ($data['is_active'] ?? $user->is_active))) {
            throw new BusinessRuleException('You cannot demote or deactivate your own account.', 'role');
        }
        if ($user && ($user->isDepartment() xor $role === UserRole::Department->value)) {
            throw new BusinessRuleException($user->isDepartment()
                ? 'A department login can\'t become an administrator or agent. Create a new user instead.'
                : 'An administrator or agent can\'t become a department login. Create a new department login instead.', 'role');
        }

        if ($role === UserRole::Department->value) {
            $departmentId = (int) ($data['department_id'] ?? $user?->department_id);
            if (! $departmentId || ! Department::whereKey($departmentId)->exists()) {
                throw new BusinessRuleException('Choose the department this login is for.', 'department_id');
            }
            $taken = User::where('department_id', $departmentId)->when($user, fn ($q) => $q->whereKeyNot($user->id))->first();
            if ($taken) {
                throw new BusinessRuleException("This department already has a login ({$taken->name}, {$taken->email}). A department can have only one.", 'department_id');
            }
            $data['department_id'] = $departmentId;
        } else {
            $data['department_id'] = null;
        }
        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        if ($user) {
            $user->update($data);
        } else {
            $user = User::create($data);
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        if ($user->isAgent()) {
            app(MasterDataService::class)->ensureAgentCash($user, $by);
        }

        return $user;
    }

    public function setActive(User $user, bool $active, User $by): User
    {
        if ($user->id === $by->id && ! $active) {
            throw new BusinessRuleException('You cannot deactivate yourself.', 'is_active');
        }
        $user->update(['is_active' => $active]); // deactivation signs out every app device (User::booted)

        return $user;
    }
}
