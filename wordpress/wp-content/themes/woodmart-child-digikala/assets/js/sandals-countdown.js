document.addEventListener('DOMContentLoaded', function () {
    const countdownEls = document.querySelectorAll('.sandals-discount-banner .countdown[data-end]');
    countdownEls.forEach(function (el) {
        const target = new Date(el.getAttribute('data-end'));
        function update() {
            const now = new Date();
            const diff = target - now;
            if (diff <= 0) {
                el.innerHTML = '<span class="time hour">00</span> : <span class="time minute">00</span> : <span class="time second">00</span>';
                return;
            }
            const hours = Math.floor(diff / (1000 * 60 * 60));
            const minutes = Math.floor((diff % (1000 * 60 * 60)) / (1000 * 60));
            const seconds = Math.floor((diff % (1000 * 60)) / 1000);
            el.innerHTML = `<span class="time hour">${String(hours).padStart(2, '0')}</span> : <span class="time minute">${String(minutes).padStart(2, '0')}</span> : <span class="time second">${String(seconds).padStart(2, '0')}</span>`;
        }
        update();
        setInterval(update, 1000);
    });
});
