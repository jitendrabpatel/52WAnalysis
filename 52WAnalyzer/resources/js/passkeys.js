import { Passkeys } from '@laravel/passkeys';

const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
Passkeys.configure({ fetch: { headers: { 'X-CSRF-TOKEN': token } } });

const friendly = (error) => {
    const name = error?.name ?? '';
    if (name === 'NotAllowedError' || name === 'AbortError') {
        return 'The request was cancelled or timed out. Please try again.';
    }

    return error?.message || 'Something went wrong with the passkey. Please try again, or use another sign-in method.';
};

const showMessage = (container, text, isError = true) => {
    if (!container) {
        return;
    }
    container.textContent = text;
    container.className = `rounded-lg px-3 py-2 text-xs font-semibold ${isError ? 'bg-rose-500/10 text-rose-700 dark:text-rose-300' : 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'}`;
};

document.querySelectorAll('[data-passkey-login]').forEach((button) => {
    const wrapper = button.closest('[data-passkey-wrap]');
    const message = wrapper?.querySelector('[data-passkey-message]');

    if (!Passkeys.isSupported()) {
        wrapper?.classList.add('hidden');

        return;
    }

    button.addEventListener('click', async () => {
        button.disabled = true;
        message?.classList.add('hidden');
        try {
            const response = await Passkeys.verify({ remember: true });
            window.location.href = response?.redirect ?? '/dashboard';
        } catch (error) {
            message?.classList.remove('hidden');
            showMessage(message, friendly(error));
            button.disabled = false;
        }
    });
});

document.querySelectorAll('[data-passkey-register]').forEach((form) => {
    const message = form.querySelector('[data-passkey-message]');
    const button = form.querySelector('button[type="submit"]');

    if (!Passkeys.isSupported()) {
        showMessage(message, 'This browser or device does not support passkeys.');
        message?.classList.remove('hidden');
        button?.setAttribute('disabled', 'disabled');

        return;
    }

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const name = form.querySelector('input[name="name"]')?.value?.trim() || 'My device';
        button.disabled = true;
        try {
            await Passkeys.register({ name });
            window.location.reload();
        } catch (error) {
            message?.classList.remove('hidden');
            showMessage(message, friendly(error));
            button.disabled = false;
        }
    });
});
