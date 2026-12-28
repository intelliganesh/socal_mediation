<div class="relative">
    <input class="h-11 w-full rounded-lg border border-[#E5E7EB] pl-3 pr-12 text-sm font-semibold text-[#111827]" id="{{ $field }}" type="password" name="{{ $field }}" autocomplete="{{ $field === 'current_password' ? 'current-password' : 'new-password' }}" @required($required)>
    <button class="absolute inset-y-0 right-0 grid w-11 place-items-center rounded-r-lg text-gray-500 hover:text-[#111827] focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2" type="button" aria-controls="{{ $field }}" aria-label="Show {{ strtolower($label) }}" title="Show {{ strtolower($label) }}" data-password-toggle="{{ strtolower($label) }}">
        <span data-password-show><i data-lucide="eye" class="h-5 w-5" aria-hidden="true"></i></span>
        <span data-password-hide hidden><i data-lucide="eye-off" class="h-5 w-5" aria-hidden="true"></i></span>
    </button>
</div>

@once
    <script>
        document.addEventListener('click', (event) => {
            const button = event.target.closest('[data-password-toggle]');
            if (!button) return;

            const input = document.getElementById(button.getAttribute('aria-controls'));
            const reveal = input.type === 'password';
            const label = (reveal ? 'Hide ' : 'Show ') + button.dataset.passwordToggle;

            input.type = reveal ? 'text' : 'password';
            button.setAttribute('aria-label', label);
            button.title = label;
            button.querySelector('[data-password-show]').hidden = reveal;
            button.querySelector('[data-password-hide]').hidden = !reveal;
        });
    </script>
@endonce
