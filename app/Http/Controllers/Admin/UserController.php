<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index()
    {
        $admin = $this->authorizeAdmin();

        return view('admin.users.index', [
            'users' => User::query()
                ->when(! $admin->hasAllApplicationAccess(), fn ($query) => $query->where('application', $admin->application))
                ->orderBy('name')
                ->paginate(12),
        ]);
    }

    public function create()
    {
        $this->authorizeAdmin();

        return view('admin.users.form', [
            'user' => new User,
            'mode' => 'create',
        ]);
    }

    public function store(Request $request)
    {
        $admin = $this->authorizeAdmin();

        $data = $this->validatedData($request);
        $application = $admin->hasAllApplicationAccess() ? ($data['application'] ?: null) : $admin->application;

        User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role' => $data['role'] ?? 'admin',
            'application' => $application,
        ]);

        return redirect()->route('admin.users.index')->with('status', 'User created.');
    }

    public function edit(User $user)
    {
        $this->authorizeUserManagement($user);

        return view('admin.users.form', [
            'user' => $user,
            'mode' => 'edit',
        ]);
    }

    public function update(Request $request, User $user)
    {
        $admin = $this->authorizeUserManagement($user);

        $data = $this->validatedData($request, $user);
        $updates = [
            'name' => $data['name'],
            'email' => $data['email'],
            'role' => $data['role'] ?? $user->role,
            'application' => $admin->hasAllApplicationAccess() ? ($data['application'] ?: null) : $admin->application,
        ];

        if ($user->email === 'admin@socal.test') {
            $updates['email'] = 'admin@socal.test';
            $updates['role'] = 'admin';
            $updates['application'] = null;
        }

        if (filled($data['password'] ?? null)) {
            $updates['password'] = Hash::make($data['password']);
        }

        $user->update($updates);

        return redirect()->route('admin.users.index')->with('status', 'User updated.');
    }

    private function validatedData(Request $request, ?User $user = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user),
            ],
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:8', 'confirmed'],
            'role' => ['sometimes', 'required', 'string', Rule::in(['admin', 'user'])],
            'application' => ['nullable', 'string', Rule::in(['socal', 'legal'])],
        ]);
    }

    private function authorizeAdmin(): User
    {
        $admin = auth()->user();
        abort_unless($admin?->isAdmin(), 403);

        return $admin;
    }

    private function authorizeUserManagement(User $user): User
    {
        $admin = $this->authorizeAdmin();
        abort_unless($admin->hasAllApplicationAccess() || $user->application === $admin->application, 403);

        return $admin;
    }
}
