const api = (action) => `?action=api/${action}`;
const $ = (selector) => document.querySelector(selector);
const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));

$('#registration-form')?.addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const status = $('#registration-status');
  const submit = form.querySelector('button[type="submit"]');
  const data = new FormData(form);
  const payload = {
    name: data.get('name'),
    gender: data.get('gender'),
    age: data.get('age'),
    parentName: data.get('parentName'),
    phone: data.get('phone'),
    email: data.get('email'),
    category: data.get('category'),
    games: data.getAll('games[]'),
    termsAccepted: data.get('termsAccepted') === 'yes'
  };
  status.textContent = 'பதிவு செய்கிறோம்… Registering…'; status.className = 'registration-status'; submit.disabled = true;
  try {
    const response = await fetch(api('register'), {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(payload)});
    const result = await response.json();
    if (!response.ok) throw new Error(result.error || 'Registration failed.');
    form.reset(); status.textContent = 'பதிவு வெற்றிகரமாக முடிந்தது! நன்றி 🎄 Registration complete. Thank you!'; status.classList.add('success');
  } catch (error) { status.textContent = error.message; status.classList.add('error'); }
  finally { submit.disabled = false; }
});

const overlay = $('#dashboard');
const showDashboard = () => { overlay.hidden = false; document.body.classList.add('modal-open'); };
const hideDashboard = () => { overlay.hidden = true; document.body.classList.remove('modal-open'); };
if (new URLSearchParams(location.search).has('dashboard')) showDashboard();
document.querySelectorAll('.admin-link').forEach((link) => {
  link.addEventListener('click', (event) => {
    event.preventDefault();
    showDashboard();
  });
});
$('.close-dash').addEventListener('click', hideDashboard);
overlay.addEventListener('click', (event) => { if (event.target === overlay) hideDashboard(); });

async function loadEntries() {
  const response = await fetch('?action=api/entries');
  if (response.status === 401) { $('.dash-login').hidden = false; $('.dash-content').hidden = true; return; }
  const result = await response.json();
  if (!response.ok) throw new Error(result.error || 'Could not load registrations.');
  $('.dash-login').hidden = true; $('.dash-content').hidden = false;
  const entries = result.entries || [];
  const gameSelect = $('#game-filter'); const selectedGame = gameSelect.value;
  gameSelect.innerHTML = '<option value="">அனைத்தும் · All games</option>' + Object.entries(result.games).map(([id,label]) => `<option value="${esc(id)}">${esc(label)}</option>`).join('');
  gameSelect.value = selectedGame;
  const junior = entries.filter((entry) => entry.category === 'junior').length;
  const senior = entries.filter((entry) => entry.category === 'senior').length;
  $('#total-count').textContent = entries.length;
  $('#game-count').textContent = result.activeGameCount ?? Object.keys(result.games).length;
  $('#category-count').textContent = `${junior} / ${senior}`;
  const genderCounts = { senior: { male: 0, female: 0 }, junior: { male: 0, female: 0 } };
  let otherOrMissing = 0;
  for (const { category, gender } of entries) {
    if ((category === 'senior' || category === 'junior') && (gender === 'male' || gender === 'female')) {
      genderCounts[category][gender]++;
    } else {
      otherOrMissing++;
    }
  }
  for (const [category, counts] of Object.entries(genderCounts)) {
    $(`#${category}-gender-count`).textContent = `${counts.male} / ${counts.female}`;
  }
  $('#other-gender-count').textContent = otherOrMissing;
  $('#other-gender-summary').hidden = otherOrMissing === 0;
  $('#missing-participant-details').hidden = entries.every(({ gender, age, parentName }) => gender && age && parentName);
  const filter = gameSelect.value;
  const rows = entries.flatMap((entry) => entry.games.filter((game) => !filter || filter === game).map((game) => ({entry,game})));
  const genderLabels = {
    male: 'ஆண் · Male',
    female: 'பெண் · Female',
    other: 'பிற · Other',
    'prefer-not-to-say': 'குறிப்பிட விருப்பமில்லை · Prefer not to say'
  };
  $('#entry-list').innerHTML = rows.map(({entry, game}) => `
    <tr role="row">
      <td class="participant-cell" role="cell" data-label="போட்டியாளர் · Participant">
        <div>
          <strong>${esc(entry.name)}</strong>
          <dl class="dashboard-participant-details">
            <div><dt>பாலினம் · Gender</dt><dd>${esc(genderLabels[entry.gender] ?? '—')}</dd></div>
            <div><dt>வயது · Age</dt><dd>${esc(entry.age || '—')}</dd></div>
            <div><dt>தாய் / தந்தை · Parent</dt><dd>${esc(entry.parentName || '—')}</dd></div>
          </dl>
        </div>
      </td>
      <td role="cell" data-label="போட்டி · Game"><span>${esc(result.games[game] || game)}</span></td>
      <td role="cell" data-label="பிரிவு · Category"><span>${entry.category === 'junior' ? 'ஜூனியர் · Junior' : 'சீனியர் · Senior'}</span></td>
      <td role="cell" data-label="தொடர்பு · Contact"><span>${esc(entry.phone)}${entry.email ? `<br><small>${esc(entry.email)}</small>` : ''}</span></td>
      <td role="cell" data-label="விதிமுறை ஒப்புதல் · Terms"><span>${entry.termsAccepted === true ? 'ஆம் · Yes' : ''}</span></td>
    </tr>
  `).join('');
  $('#empty-state').hidden = rows.length > 0;
  const exportLink = $('.export-btn'); exportLink.href = `?action=api/export${filter ? `&game=${encodeURIComponent(filter)}` : ''}`;
}

$('#login-form').addEventListener('submit', async (event) => {
  event.preventDefault(); const error = $('.login-error'); error.textContent = '';
  const response = await fetch(api('login'), {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({password:$('#password').value})});
  const result = await response.json();
  if (!response.ok) { error.textContent = result.error || 'Could not sign in.'; return; }
  $('#password').value = ''; loadEntries().catch((issue) => { error.textContent = issue.message; });
});
$('.logout-btn').addEventListener('click', async () => { await fetch(api('logout'), {method:'POST'}); $('.dash-content').hidden = true; $('.dash-login').hidden = false; });
$('#game-filter').addEventListener('change', () => loadEntries().catch((error) => { $('#empty-state').textContent = error.message; }));
