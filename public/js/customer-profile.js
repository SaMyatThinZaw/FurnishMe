(() => {
    document.querySelectorAll('.password-toggle').forEach((button) => {
        const input = document.getElementById(button.getAttribute('aria-controls'));
        const icon = button.querySelector('.bi');
        if (!input || !icon || input.type !== 'password') return;

        button.hidden = false;
        button.addEventListener('click', () => {
            const visible = input.type === 'password';
            input.type = visible ? 'text' : 'password';
            button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
            icon.classList.toggle('bi-eye', !visible);
            icon.classList.toggle('bi-eye-slash', visible);
        });
    });
})();
