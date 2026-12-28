// ── Search debounce ──────────────────────────────
const searchInput = document.querySelector('input[name="q"]');
if (searchInput) {
  let timer;
  searchInput.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(() => searchInput.form.submit(), 550);
  });
}

// ── Celular: menú y filtros plegables ────────────
document.addEventListener('DOMContentLoaded', () => {
  const navToggle = document.getElementById('navToggle');
  const siteNav   = document.getElementById('siteNav');
  if (navToggle && siteNav) {
    const setNav = open => {
      siteNav.classList.toggle('open', open);
      navToggle.setAttribute('aria-expanded', open);
      navToggle.textContent = open ? '✕ Cerrar' : '☰ Menú';
    };
    navToggle.addEventListener('click', () => setNav(!siteNav.classList.contains('open')));
    document.addEventListener('click', e => { if (!e.target.closest('header')) setNav(false); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') setNav(false); });
  }

  document.querySelectorAll('.filters-toggle').forEach(btn => {
    btn.addEventListener('click', () => {
      btn.setAttribute('aria-expanded', btn.form.classList.toggle('open'));
    });
  });
});

// ── Animate stat bars ────────────────────────────
document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.bar-fill').forEach(el => {
    const target = el.style.width;
    el.style.width = '0';
    setTimeout(() => { el.style.width = target; }, 120);
  });
});

// ── Subida de fotos: una zona por tipo (auto real / miniatura) ──
function previewImages(input, preview) {
  preview.innerHTML = '';
  preview.classList.toggle('has-files', input.files.length > 0);
  Array.from(input.files).slice(0, 5).forEach(file => {
    const img = document.createElement('img');
    img.alt = file.name;
    img.src = URL.createObjectURL(file);
    img.onload = () => URL.revokeObjectURL(img.src);
    preview.appendChild(img);
  });
}

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.upload-zone').forEach(zone => {
    const input   = zone.querySelector('input[type=file]');
    const preview = zone.querySelector('.upload-preview');
    if (!input || !preview) return;

    input.addEventListener('change', () => previewImages(input, preview));
    zone.addEventListener('click', e => { if (e.target !== input) input.click(); });
    zone.addEventListener('dragover', e => { e.preventDefault(); zone.classList.add('dragover'); });
    zone.addEventListener('dragleave', () => zone.classList.remove('dragover'));
    zone.addEventListener('drop', e => {
      e.preventDefault();
      zone.classList.remove('dragover');
      if (!e.dataTransfer.files.length) return;
      input.files = e.dataTransfer.files;
      previewImages(input, preview);
    });
  });
});

// ── Carrusel últimas incorporaciones ─────────────
let _carIdx = 0;

function carouselGoTo(idx) {
  const track  = document.getElementById('carouselTrack');
  const dots   = document.querySelectorAll('.carousel-dot');
  const slides = document.querySelectorAll('.carousel-slide');
  if (!track || !slides.length) return;

  _carIdx = (idx + slides.length) % slides.length;
  track.style.transform = `translateX(-${_carIdx * 100}%)`;

  dots.forEach((d, i) => d.classList.toggle('active', i === _carIdx));

  // Ocultar/mostrar flechas si solo hay 1 slide
  const prev = document.querySelector('.carousel-prev');
  const next = document.querySelector('.carousel-next');
  if (prev && next) {
    const show = slides.length > 1;
    prev.style.visibility = show ? 'visible' : 'hidden';
    next.style.visibility = show ? 'visible' : 'hidden';
  }
}

function carouselMove(dir) { carouselGoTo(_carIdx + dir); }

// Touch / swipe support
document.addEventListener('DOMContentLoaded', () => {
  const track = document.getElementById('carouselTrack');
  if (!track) return;
  carouselGoTo(0); // init
  let startX = 0;
  track.addEventListener('touchstart', e => { startX = e.touches[0].clientX; }, { passive: true });
  track.addEventListener('touchend',   e => {
    const diff = startX - e.changedTouches[0].clientX;
    if (Math.abs(diff) > 40) carouselMove(diff > 0 ? 1 : -1);
  });
});
