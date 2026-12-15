// Password Toggle
const togglePassword = document.querySelector('.toggle-password');
const passwordInput = document.getElementById('password');

togglePassword.addEventListener('click', function () {
    // Toggle the type attribute
    const type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
    passwordInput.setAttribute('type', type);
    
    // Optional: Toggle an active class to change icon opacity/color
    this.classList.toggle('active');
});

// password meter bar
const passwordField = document.getElementById('password');
const strengthBar = document.getElementById('password-strength-bar');

passwordField.addEventListener('input', () => {
    const val = passwordField.value;
    let score = 0;

    if (!val) {
        strengthBar.style.width = '0%';
        return;
    }

    // Basic criteria checks
    if (val.length >= 8) score++;
    if (/[A-Z]/.test(val) && /[a-z]/.test(val)) score++;
    if (/[0-9]/.test(val)) score++;
    if (/[^A-Za-z0-9]/.test(val)) score++;

    // Map score to width and colors matching your palette
    switch (score) {
        case 0:
        case 1:
            strengthBar.style.width = '25%';
            strengthBar.style.background = '#FF7A59'; // Weak (HubSpot Coral)
            break;
        case 2:
            strengthBar.style.width = '50%';
            strengthBar.style.background = '#FFB900'; // Fair (Warning Gold)
            break;
        case 3:
            strengthBar.style.width = '75%';
            strengthBar.style.background = 'var(--color-electric-purple)'; // Good
            break;
        case 4:
            strengthBar.style.width = '100%';
            strengthBar.style.background = 'var(--color-vibrant-teal)'; // Strong
            break;
    }
});