<x-admin.layout heading="Change Password" subheading="Update the password used to sign in to your account.">
    <form class="max-w-2xl rounded-lg border border-[#E5E7EB] bg-white p-6 shadow-[0_10px_30px_rgba(17,24,39,0.04)]" method="post" action="{{ route('admin.password.update') }}">
        @csrf
        @method('put')

        <div class="grid gap-5">
            @foreach(['current_password' => 'Current Password', 'password' => 'New Password', 'password_confirmation' => 'Confirm New Password'] as $field => $label)
                <div class="grid gap-2">
                    <label class="text-sm font-bold text-[#111827]" for="{{ $field }}">{{ $label }}</label>
                    @include('admin.auth.password-input', ['required' => true])
                    @if($field === 'password')
                        <span class="text-xs font-semibold text-gray-500">Minimum 8 characters.</span>
                    @endif
                </div>
            @endforeach
        </div>

        <button class="admin-brand-button mt-6 inline-flex h-11 items-center justify-center rounded-lg px-5 text-sm font-bold" type="submit">Update Password</button>
    </form>
</x-admin.layout>
