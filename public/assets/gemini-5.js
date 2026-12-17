/**
 * Interactions UI — Documentation musicale (Expertise Gemini)
 */

function lancerAnalyse(form) {
  const btn = form.querySelector('.btn-go');
  const wheel = form.querySelector('.loading-wheel');
  if (btn) btn.style.display = 'none';
  if (wheel) wheel.classList.add('active');
}

function copieFallback(text, onDone) {
  const area = document.createElement('textarea');
  area.value = text;
  area.setAttribute('readonly', '');
  area.style.position = 'fixed';
  area.style.opacity = '0';
  document.body.appendChild(area);
  area.select();
  try {
    document.execCommand('copy');
    onDone();
  } finally {
    document.body.removeChild(area);
  }
}

function copierBloc(targetId, btnEl) {
  const el = document.getElementById(targetId);
  if (!el) return;

  const text = el.textContent ?? '';
  const confirmerCopie = () => {
    if (!btnEl) return;
    const oldLabel = btnEl.textContent;
    btnEl.textContent = 'Copié !';
    setTimeout(() => {
      btnEl.textContent = oldLabel;
    }, 1500);
  };

  if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
    navigator.clipboard.writeText(text).then(confirmerCopie).catch(() => {
      copieFallback(text, confirmerCopie);
    });
    return;
  }

  copieFallback(text, confirmerCopie);
}

document.addEventListener('DOMContentLoaded', () => {
  const form = document.querySelector('form.search-card');
  if (form) {
    form.addEventListener('submit', () => lancerAnalyse(form));
  }

  document.querySelectorAll('[data-copy-target]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const targetId = btn.getAttribute('data-copy-target');
      if (targetId) {
        copierBloc(targetId, btn);
      }
    });
  });
});
