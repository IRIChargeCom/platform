/* =============================================
   Login Page — Interactive Animations (JS)
   ============================================= */

document.addEventListener('DOMContentLoaded', () => {

    // --- 1. Particle System ---
    const particlesContainer = document.getElementById('particles');
    if (particlesContainer) {
        createParticles(particlesContainer);
    }

    // --- 2. Typing Effect ---
    const titleEl = document.getElementById('login-title');
    if (titleEl) {
        const text = titleEl.getAttribute('data-text') || '';
        titleEl.textContent = '';
        typeText(titleEl, text, 60);
    }

    // --- 3. Ripple Effect on Button ---
    const loginBtn = document.getElementById('login-btn');
    if (loginBtn) {
        loginBtn.addEventListener('click', createRipple);
    }

    // --- 4. Password Toggle ---
    const toggleBtn = document.getElementById('password-toggle');
    const passwordInput = document.getElementById('password');
    if (toggleBtn && passwordInput) {
        toggleBtn.addEventListener('click', (e) => {
            e.preventDefault();
            const isPassword = passwordInput.type === 'password';
            passwordInput.type = isPassword ? 'text' : 'password';
            const icon = toggleBtn.querySelector('i');
            if (icon) {
                icon.className = isPassword ? 'bi bi-eye-slash' : 'bi bi-eye';
            }
            toggleBtn.style.transform = 'scale(0.85)';
            setTimeout(() => toggleBtn.style.transform = 'scale(1)', 150);
        });
    }

    // --- 5. Card Tilt Effect (Parallax) ---
    const card = document.querySelector('.login-card');
    if (card && window.innerWidth > 768) {
        document.addEventListener('mousemove', (e) => {
            const xAxis = (window.innerWidth / 2 - e.pageX) / 60;
            const yAxis = (window.innerHeight / 2 - e.pageY) / 60;
            card.style.transform = `rotateY(${xAxis}deg) rotateX(${yAxis}deg)`;
        });
        document.addEventListener('mouseleave', () => {
            card.style.transform = 'rotateY(0deg) rotateX(0deg)';
        });
    }

    // --- 6. Shake on Error ---
    const errorAlert = document.querySelector('.login-error');
    if (errorAlert && card) {
        card.classList.add('shake');
        setTimeout(() => card.classList.remove('shake'), 600);
    }

    // --- 7. Form Submit Loading ---
    const loginForm = document.getElementById('login-form');
    if (loginForm && loginBtn) {
        loginForm.addEventListener('submit', () => {
            loginBtn.classList.add('loading');
        });
    }

    // --- 8. Input Focus Glow ---
    document.querySelectorAll('.login-input').forEach(input => {
        input.addEventListener('focus', () => {
            input.closest('.login-form-group')?.classList.add('focused');
        });
        input.addEventListener('blur', () => {
            input.closest('.login-form-group')?.classList.remove('focused');
            // Simple validation visual
            if (input.value.trim().length > 0) {
                input.classList.add('valid');
                input.classList.remove('invalid');
            } else {
                input.classList.remove('valid');
            }
        });
    });

});

// ===== Helper Functions =====

/**
 * Create floating particles
 */
function createParticles(container) {
    const colors = [
        'rgba(99, 102, 241, 0.5)',
        'rgba(167, 139, 250, 0.4)',
        'rgba(6, 182, 212, 0.4)',
        'rgba(129, 140, 248, 0.35)',
        'rgba(244, 114, 182, 0.3)'
    ];

    const count = window.innerWidth < 768 ? 20 : 40;

    for (let i = 0; i < count; i++) {
        const particle = document.createElement('div');
        particle.classList.add('particle');

        const size = Math.random() * 6 + 2;
        const x = Math.random() * 100;
        const duration = Math.random() * 15 + 10;
        const delay = Math.random() * 15;
        const colorIdx = Math.floor(Math.random() * colors.length);
        const drift = (Math.random() - 0.5) * 200;

        particle.style.cssText = `
            width: ${size}px;
            height: ${size}px;
            left: ${x}%;
            background: ${colors[colorIdx]};
            animation-duration: ${duration}s;
            animation-delay: ${delay}s;
            box-shadow: 0 0 ${size * 2}px ${colors[colorIdx]};
        `;

        // Add horizontal drift via custom keyframe
        particle.style.setProperty('--drift', `${drift}px`);

        container.appendChild(particle);
    }

    // Add drift support via injected keyframe
    if (!document.getElementById('particle-drift-style')) {
        const style = document.createElement('style');
        style.id = 'particle-drift-style';
        style.textContent = `
            .particle {
                animation-name: floatParticleDrift !important;
            }
            @keyframes floatParticleDrift {
                0% {
                    opacity: 0;
                    transform: translateY(100vh) translateX(0) scale(0);
                }
                10% { opacity: 0.6; }
                50% { transform: translateY(50vh) translateX(var(--drift, 0px)) scale(0.8); }
                90% { opacity: 0.6; }
                100% {
                    opacity: 0;
                    transform: translateY(-10vh) translateX(calc(var(--drift, 0px) * -0.5)) scale(1);
                }
            }
        `;
        document.head.appendChild(style);
    }
}

/**
 * Type text character by character (RTL-friendly)
 */
function typeText(element, text, speed) {
    let i = 0;
    const cursor = document.createElement('span');
    cursor.className = 'typing-cursor';
    element.appendChild(cursor);

    function type() {
        if (i < text.length) {
            cursor.insertAdjacentText('beforebegin', text.charAt(i));
            i++;
            setTimeout(type, speed);
        } else {
            // Remove cursor after a delay
            setTimeout(() => {
                cursor.style.animation = 'none';
                cursor.style.opacity = '0';
                cursor.style.transition = 'opacity 0.5s ease';
            }, 2000);
        }
    }

    setTimeout(type, 800); // Start after card entrance
}

/**
 * Create ripple effect on button click
 */
function createRipple(e) {
    const btn = e.currentTarget;
    const rect = btn.getBoundingClientRect();
    const ripple = document.createElement('span');
    ripple.classList.add('ripple');

    const size = Math.max(rect.width, rect.height);
    ripple.style.width = ripple.style.height = `${size}px`;
    ripple.style.left = `${e.clientX - rect.left - size / 2}px`;
    ripple.style.top = `${e.clientY - rect.top - size / 2}px`;

    btn.appendChild(ripple);
    setTimeout(() => ripple.remove(), 600);
}
