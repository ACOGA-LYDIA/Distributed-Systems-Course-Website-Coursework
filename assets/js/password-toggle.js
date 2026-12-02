document.querySelectorAll('.password-toggle').forEach(function (button) {
    button.addEventListener('click', function () {
        var input = button.parentElement.querySelector('input[type="password"], input[type="text"]');
        if (!input) {
            return;
        }

        var showing = input.type === 'password';
        input.type = showing ? 'text' : 'password';
        button.textContent = showing ? 'Hide' : 'Show';
        button.setAttribute('aria-label', showing ? 'Hide password' : 'Show password');
        button.setAttribute('aria-pressed', showing ? 'true' : 'false');
    });
});
