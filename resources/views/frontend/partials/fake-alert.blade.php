<style>
/* ===== FAKE TRANSACTION NOTIFICATIONS ===== */
:root {
  --notif-w: 400px;
  --notif-gap: 14px;
  --accent1: #0b74ff;
  --bg: #ffffff;
  --muted: #6b7785;
  --shadow: 0 10px 35px rgba(2, 12, 30, 0.12);
}

.notif-stack {
  position: fixed;
  left: 50%;
  bottom: 30px;
  transform: translateX(-50%);
  display: flex;
  flex-direction: column-reverse;
  gap: var(--notif-gap);
  z-index: 99999;
  width: 100%;
  max-width: var(--notif-w);
  pointer-events: none;
}

.notif {
  width: 100%;
  background: var(--bg);
  border-radius: 14px;
  box-shadow: var(--shadow);
  display: flex;
  gap: 12px;
  padding: 14px 16px;
  align-items: flex-start;
  transform-origin: bottom center;
  opacity: 0;
  transform: translateY(12px) scale(.96);
  transition: opacity .25s ease, transform .25s ease;
  pointer-events: auto;
  border: 1px solid rgba(2,12,30,0.04);
}
.notif.show { opacity: 1; transform: translateY(0) scale(1); }

.notif .icon {
  flex: 0 0 46px; height: 46px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: white; font-weight: 700;
  font-size: 18px;
}

.notif.deposit .icon { background: linear-gradient(135deg,#16a34a,#4ade80); }
.notif.withdrawal .icon { background: linear-gradient(135deg,#e11d48,#fb7185); }
.notif.investment .icon { background: linear-gradient(135deg,#0ea5e9,#2563eb); }

.notif .content { flex: 1; min-width: 0; }
.meta { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
.title { font-weight: 700; font-size: 14px; }
.time { font-size: 12px; color: var(--muted); }
.body { margin-top: 6px; font-size: 13px; color: #111; line-height: 1.35; }
</style>

<!-- Notification Container -->
<div id="notifStack" class="notif-stack" aria-live="polite" aria-atomic="false"></div>

<script>
/* ===== GLOBAL FAKE TRANSACTION NOTIFICATIONS ===== */
(function(){
  const NAMES = [
    "James","Sophia","Liam","Olivia","Noah","Emma","Ava","William","Isabella",
    "Mason","Lucas","Mia","Ethan","Charlotte","Amelia","Benjamin","Harper",
    "Daniel","Ella","Alexander","Henry","Emily","Michael","Grace","Sebastian",
    "Aiden","Lily","Evelyn","David","Isla","Jacob","Zoe","Oliver","Chloe","Leo","Scarlett"
  ];
  const LOCS = [
    "New York","London","Toronto","Berlin","Sydney","Amsterdam","Dubai","Paris","Dublin",
    "Singapore","Los Angeles","Cape Town","Melbourne","Madrid","Rome","Stockholm","Zurich"
  ];
  const TYPES = ["deposit","withdrawal","investment"];

  const MESSAGES = {
    deposit: [
      (n,a,l,t)=>`${n} from ${l} deposited <b>$${a}</b> — ${t}`,
      (n,a,l,t)=>`${n} successfully made a deposit of <b>$${a}</b> — ${t}`,
      (n,a,l,t)=>`${n} added <b>$${a}</b> to their wallet — ${t}`
    ],
    withdrawal: [
      (n,a,l,t)=>`${n} from ${l} withdrew <b>$${a}</b> — ${t}`,
      (n,a,l,t)=>`${n} just completed a withdrawal of <b>$${a}</b> — ${t}`,
      (n,a,l,t)=>`$${a} withdrawn successfully by ${n} — ${t}`
    ],
    investment: [
      (n,a,l,t)=>`${n} from ${l} started an investment with <b>$${a}</b> — ${t}`,
      (n,a,l,t)=>`${n} invested <b>$${a}</b> into a new plan — ${t}`,
      (n,a,l,t)=>`New investment worth <b>$${a}</b> by ${n} — ${t}`
    ]
  };

  const stack = document.getElementById('notifStack');

  // Helpers
  function rand(a){ return a[Math.floor(Math.random() * a.length)] }
  function randInt(min,max){ return Math.floor(Math.random()*(max-min+1))+min }
  function fmt(n){
    const s = String(Math.round(n)), out = [];
    for(let i=s.length;i>0;i-=3){ out.unshift(s.slice(Math.max(0,i-3),i)) }
    return out.join(',');
  }
  function randomPastTime(){
    const minsAgo = randInt(1,59);
    const now = new Date();
    const past = new Date(now.getTime() - minsAgo*60000);
    const time = past.toLocaleTimeString('en-US',{hour:'2-digit',minute:'2-digit'});
    const date = past.toLocaleDateString('en-US',{month:'short',day:'numeric'});
    return `${date} • ${time}`;
  }

  // Core notification builder
  function show(type,title,body){
    const el = document.createElement('div');
    el.className = `notif ${type}`;
    el.innerHTML = `
      <div class="icon">$</div>
      <div class="content">
        <div class="meta">
          <div class="title">${title}</div>
          <div class="time">${new Date().toLocaleTimeString('en-US',{hour:'2-digit',minute:'2-digit'})}</div>
        </div>
        <div class="body">${body}</div>
      </div>
    `;
    stack.appendChild(el);
    requestAnimationFrame(()=> el.classList.add('show'));
    setTimeout(()=>{ el.classList.remove('show'); setTimeout(()=>el.remove(),300); }, 9000);
  }

  function triggerFake(){
    const name = rand(NAMES);
    const loc = rand(LOCS);
    const amt = fmt(randInt(5000, 350000));
    const type = rand(TYPES);
    const time = randomPastTime();
    const msg = rand(MESSAGES[type])(name, amt, loc, time);
    const title = type.charAt(0).toUpperCase() + type.slice(1);
    show(type, title, msg);
  }

  // loop random intervals
  function loop(){
    triggerFake();
    const next = randInt(7000, 20000); // 7–20 seconds
    setTimeout(loop, next);
  }
  loop();
})();
</script>
