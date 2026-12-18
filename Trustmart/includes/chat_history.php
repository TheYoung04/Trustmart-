// Shared by both order dashboards. A fetch alone never acknowledges a message.
const chatStream = document.getElementById('chat-messages-stream');
let historyRequest, readTimer;
function scheduleRead() {
  clearTimeout(readTimer);
  readTimer = setTimeout(async () => {
    if (document.hidden || !chatStream.offsetHeight) return;
    const rect = chatStream.getBoundingClientRect();
    const visible = [...chatStream.querySelectorAll('[data-unread="1"]')].filter(el => {
      const box = el.getBoundingClientRect();
      return box.bottom > Math.max(0,rect.top) && box.top < Math.min(innerHeight,rect.bottom);
    }).slice(0,300);
    if (!visible.length) return;
    try {
      const body = new URLSearchParams({contact_id:chatStream.dataset.contact,ids:visible.map(el=>el.dataset.id).join(',')});
      const reply = await fetch('../chat_api.php?action=mark_visible',{method:'POST',body});
      if ((await reply.json()).success) visible.forEach(el=>el.dataset.unread='0');
    } catch { /* Retry at the next visible refresh. */ }
  }, 250);
}
chatStream.addEventListener('scroll',scheduleRead);
window.addEventListener('scroll',scheduleRead);
window.addEventListener('resize',scheduleRead);
document.addEventListener('visibilitychange',scheduleRead);

async function loadChatMessages(contactId, before=0) {
  if (window.activeContactId !== contactId) return;
  const streamEl = chatStream;
  const changed = streamEl.dataset.contact !== String(contactId);
  if (!changed && !before && historyRequest?.older) return;
  if (changed) {
    streamEl.dataset.contact=String(contactId);
    streamEl.replaceChildren();
  }
  const request = historyRequest = {older:!!before};
  try {
    const res = await fetch(`../chat_api.php?action=get_messages&contact_id=${contactId}&before=${before}`);
    const data = await res.json();
    if (request !== historyRequest || window.activeContactId !== contactId || !data.success) return;
    const myId = <?= (int)current_user()['user_id'] ?>;
    let last = Number(streamEl.lastElementChild?.dataset.id || 0);
    const atBottom = streamEl.scrollHeight-streamEl.clientHeight-streamEl.scrollTop<40;
    const rows = data.messages.filter(m=>before || Number(m.message_id)>last);
    // If more than a page arrived while offline, restart at the latest
    // page so the intervening history remains reachable via the cursor.
    if (!before && last && data.more && rows.length===300) last=0;
    if (!before && !last && !rows.length) {
      streamEl.textContent = 'Mula bersembang. Hantarkan mesej pertama anda.';
      return;
    }
    if (!before && last && !rows.length) return;
    const html = rows.map(m => {
      const isMe = Number(m.sender_id) === myId;
      const align = isMe ? 'align-self: flex-end; background: var(--gold-pale); border-bottom-right-radius: 2px;' : 'align-self: flex-start; background: #fff; border-bottom-left-radius: 2px;';
      const timeStr = new Date(m.created_at).toLocaleTimeString('ms-MY', { hour: '2-digit', minute: '2-digit', hour12: false });

      const productCard = m.product_name ? `
        <a href="../product.php?id=${m.product_id}" style="text-decoration:none; display:block; background:var(--cream2); padding:8px; border-radius:6px; border:1px solid var(--cream3); margin-bottom:6px; font-size:11px; color:var(--ink); text-align:left;">
          📦 <b>${escapeHtml(m.product_name)}</b><br>
          <span style="font-weight:600;">RM ${parseFloat(m.product_price).toFixed(2)}</span>
        </a>
      ` : '';

      return `
        <div data-id="${Number(m.message_id)}" data-unread="${!isMe && !Number(m.is_read) ? 1 : 0}" style="flex-shrink:0;max-width: 70%; padding: 10px 14px; border-radius: 12px; font-size: 13px; color: var(--ink); ${align} box-shadow: 0 1px 2px rgba(0,0,0,0.05);">
          ${productCard}
          <div style="white-space: pre-wrap; word-break: break-word; text-align:left;">${escapeHtml(m.message_text)}</div>
          <div style="font-size: 9px; color: var(--ink4); text-align: right; margin-top: 4px; line-height: 1;">${timeStr}</div>
        </div>
      `;
    }).join('');
    const height = streamEl.scrollHeight;
    const oldTop = streamEl.scrollTop;
    if (!last) streamEl.replaceChildren();
    if (before || !last) {
      streamEl.querySelector('[data-older]')?.remove();
      streamEl.insertAdjacentHTML('afterbegin',html);
      if (data.more) {
        const more = document.createElement('button');
        more.className='btn btn-sm';
        more.dataset.older='1';
        more.textContent='Muat mesej terdahulu';
        more.onclick=()=>loadChatMessages(contactId,Number(rows[0].message_id));
        streamEl.prepend(more);
      }
    } else {
      streamEl.insertAdjacentHTML('beforeend',html);
    }
    if (before) streamEl.scrollTop = oldTop+streamEl.scrollHeight-height;
    else if (!last || atBottom) streamEl.scrollTop=streamEl.scrollHeight;
  } catch (e) {
    console.error('loadChatMessages error:', e);
  } finally {
    if (request===historyRequest) { historyRequest=null; scheduleRead(); }
  }
}

