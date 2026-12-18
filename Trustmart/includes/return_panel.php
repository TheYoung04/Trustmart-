<style>
  .return-section {margin-bottom:28px;font-size:14px;line-height:1.5;container-type:inline-size}
  .return-heading,.return-heading h2,.return-stage,.return-due dd,.return-icon {display:flex;align-items:center;gap:8px}
  .return-heading {justify-content:space-between;margin-bottom:12px}
  .return-heading h2 {font:400 21px 'DM Serif Display',serif}
  .return-heading h2 span {font:600 12px 'DM Sans',sans-serif;color:var(--ink3);background:#e6e9ef;padding:3px 8px;border-radius:18px}
  .return-heading [data-reload] {padding:6px 11px;min-height:34px}
  .return-item {background:white;border:1px solid var(--cream3);border-radius:var(--r);box-shadow:var(--shadow-sm);overflow-wrap:anywhere;margin-top:10px}
  .return-item summary {cursor:pointer;color:var(--ink);font-weight:500}
  .return-item>summary {display:grid;grid-template-columns:auto 1fr auto auto;align-items:center;gap:14px;padding:17px 20px;list-style:none;border-radius:var(--r)}
  .return-item>summary::-webkit-details-marker {display:none}
  .return-item>summary:hover {background:#fcfcfd}
  .return-icon {width:42px;height:42px;background:var(--gold-pale);color:#946711;border-radius:12px;justify-content:center}
  .return-title b {display:block;font-size:15px;font-weight:600}
  .return-title small,.return-amounts dt,.return-events time {font-size:12px;color:var(--ink3);font-weight:400}
  .return-stage {color:#875807;background:#fff6df;border:1px solid #f5e3b4;padding:5px 11px;border-radius:20px;font-weight:600;font-size:12px;max-width:30ch}
  .return-stage::before {content:'';width:6px;height:6px;flex:none;background:currentColor;border-radius:50%}
  .return-stage.complete {color:var(--green);background:var(--green-bg);border-color:#cce8db}
  .return-stage.alert {background:var(--red-bg);color:var(--red);border-color:#fad9d6}
  .return-arrow {color:var(--ink3)}
  .return-item[open] .return-arrow {transform:rotate(180deg)}
  .return-body {padding:0 20px 18px}
  .return-amounts {display:flex;flex-wrap:wrap;gap:14px 0;background:var(--cream);border-radius:10px;padding:14px 0;font-variant-numeric:tabular-nums}
  .return-amounts>div {padding:0 20px;flex:1 1 auto}
  .return-amounts>div+div {border-left:1px solid var(--cream3)}
  .return-amounts dd {margin:3px 0 0;font-weight:600;font-size:16px}
  .return-amounts>div:nth-child(2) dd {color:var(--green)}
  .return-due dd {font-size:14px;gap:6px;color:var(--ink2)}
  .return-due.alert :is(dt,dd) {color:var(--red)}
  .return-events {display:flex;flex-wrap:wrap;gap:12px 32px;margin:16px 0 0;list-style:none;padding:0}
  .return-events li {display:grid;grid-template-columns:20px 1fr;gap:0 8px;font-size:13px;font-weight:500}
  .return-events time {grid-column:2}
  .return-events li::before {content:'✓';border-radius:50%;background:var(--green-bg);color:var(--green);text-align:center;font-weight:700;line-height:20px;height:20px}
  @container (max-width:730px) {
    .return-item>summary {grid-template-columns:auto 1fr auto;gap:8px 10px;padding:14px}
    .return-stage {grid-column:1/3;justify-self:start;max-width:none}
    .return-arrow {grid-area:1/3}
    .return-body {padding:0 14px 14px}
    .return-amounts {display:grid;grid-template-columns:1fr 1fr}
    .return-amounts>div {padding:0 10px}
    .return-amounts>div:nth-child(3) {border:0}
    .return-amounts dd {font-size:14px}
    .return-due dd {font-size:12px}
    .return-due svg {display:none}
    .return-amounts dt {font-size:11px}
  }
  .return-item p,.return-item details { margin:10px 0 }
  .return-time { color:var(--ink3); font-size:12px }
  .return-item form { display:grid; justify-items:start; gap:10px; margin-top:12px }
  .return-item label { font-size:13px; min-width:0; max-width:100% }
  .return-item input[type=file] { display:block; max-width:100%; margin-top:6px }
  .return-item img { max-width:100%; max-height:150px; border-radius:8px }
  .return-item textarea { width:100%; max-width:440px; padding:10px; font:inherit }
  .return-item [data-remove] { background:none; border:0; color:var(--red); cursor:pointer }
</style>
<div id="item-returns" aria-live="polite"></div>
<script>
const reloadItemReturns = (() => {
  const panel = document.getElementById('item-returns');
  const url = 'item_returns.php?view=<?= $returnView ?>';
  const previews = new Set();
  let busy = false;
  async function load() {
    if (busy) return;
    busy = true;
    try {
      const response = await fetch(url, {headers:{Accept:'application/json'}});
      if (!response.ok || response.redirected) throw Error();
      const html = await response.text();
      previews.forEach(src => URL.revokeObjectURL(src));
      previews.clear();
      panel.innerHTML = html;
      const counts = response.headers.get('X-Order-Counts');
      if (counts) renderPendingNotify(JSON.parse(counts));
    } catch {
      panel.innerHTML = 'Gagal memuatkan pemulangan. <button class="btn btn-sm" data-reload>Cuba lagi</button>';
    } finally { busy = false; }
  }
  panel.addEventListener('click', e => {
    if (e.target.closest('[data-reload]')) load();
    if (e.target.hasAttribute('data-remove')) {
      const input = e.target.form.elements.photo;
      input.value = '';
      input.dispatchEvent(new Event('change', {bubbles:true}));
    }
  });
  panel.addEventListener('change', e => {
    const input = e.target;
    if (input.name !== 'photo') return;
    const img = input.form.querySelector('img');
    if (img.hasAttribute('src')) {
      previews.delete(img.src);
      URL.revokeObjectURL(img.src);
      img.removeAttribute('src');
    }
    const file = input.files[0];
    if (file && (!['image/jpeg','image/png','image/webp'].includes(file.type) || file.size > 5242880)) {
      input.value = '';
      showToast('Pilih gambar JPG, PNG atau WebP sehingga 5 MB.', 'error');
    }
    img.hidden = input.form.querySelector('[data-remove]').hidden = !input.files.length;
    if (!img.hidden) {
      img.src = URL.createObjectURL(file);
      previews.add(img.src);
    }
  });
  panel.addEventListener('submit', async e => {
    e.preventDefault();
    const form = e.target;
    if (busy || (form.dataset.confirm && !confirm(form.dataset.confirm))) return;
    busy = true;
    const button = form.querySelector('.btn');
    button.disabled = true;
    try {
      const response = await fetch(url, {method:'POST', body:new FormData(form), headers:{Accept:'application/json'}});
      const data = await response.json();
      showToast(data.message, data.success ? 'success' : 'error');
      if (!data.success && response.status !== 409) return;
    } catch {
      showToast('Semak status pemulangan sebelum mencuba lagi.', 'error');
      return;
    } finally {
      busy = false;
      button.disabled = false;
    }
    await load();
  });
  return load;
})();
</script>
