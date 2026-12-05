(function () {
    'use strict';

    var GAP = 32;        // jarak antar pengulangan teks (px) — harus sama dengan .ec-clone margin-left
    var SPEED = 40;      // kecepatan geser (px per detik)

    function setup(marquee) {
        var track = marquee.querySelector('.ec-track');
        var item = track && track.querySelector('.ec-item:not(.ec-clone)');
        if (!track || !item) return;

        // reset kondisi sebelumnya (saat resize / font selesai dimuat)
        var old = track.querySelector('.ec-clone');
        if (old) old.remove();
        track.classList.remove('is-scrolling');
        track.style.removeProperty('--ec-dist');
        track.style.removeProperty('--ec-dur');

        if (item.scrollWidth <= marquee.clientWidth + 1) return;   // muat, tidak perlu bergeser

        var width = item.scrollWidth;
        var clone = item.cloneNode(true);
        clone.classList.add('ec-clone');
        clone.setAttribute('aria-hidden', 'true');
        track.appendChild(clone);
        track.style.setProperty('--ec-dist', (width + GAP) + 'px');
        track.style.setProperty('--ec-dur', Math.max(5, (width + GAP) / SPEED).toFixed(2) + 's');
        track.classList.add('is-scrolling');
    }

    function run() {
        document.querySelectorAll('.ec-marquee').forEach(setup);
    }

    var timer = null;
    window.addEventListener('resize', function () {
        clearTimeout(timer);
        timer = setTimeout(run, 150);
    });
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run); else run();
    window.addEventListener('load', run);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(run);
    // kartu yang disembunyikan lalu ditampilkan lagi (filter kategori beranda) perlu diukur ulang
    document.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('#home-chips')) setTimeout(run, 50);
    });
})();
