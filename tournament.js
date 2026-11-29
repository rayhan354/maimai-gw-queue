(() => {
    const app = document.getElementById('tournament-app');
    if (!app) return;
    const content = document.getElementById('tournament-content');
    const message = document.getElementById('tournament-message');
    const isAdmin = app.dataset.admin === '1';
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const tokenKey = 'maimai-tournament-player-token-v1';
    let token = localStorage.getItem(tokenKey) || '';
    let snapshot = null;
    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const num = (value) => value === null || value === undefined || value === '' ? '—' : (Number.isFinite(Number(value)) ? Number(value).toLocaleString(undefined, { maximumFractionDigits: 4 }) : '—');
    const wibDateParts = (seconds, month = 'short') => Object.fromEntries(new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Jakarta', day: '2-digit', month, year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date(Number(seconds) * 1000)).filter((part) => part.type !== 'literal').map((part) => [part.type, part.value]));
    const date = (seconds) => {
        if (!seconds) return '—';
        const parts = wibDateParts(seconds);
        return `${parts.day}-${parts.month}-${parts.year}, ${parts.hour}:${parts.minute} WIB`;
    };
    const candidateDrawCount = (registrants) => registrants < 2 ? 0 : registrants <= 4 ? 2 : registrants <= 8 ? 4 : registrants <= 16 ? 8 : 16;
    const wibDateTimeInput = (seconds) => {
        const parts = wibDateParts(seconds, '2-digit');
        return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
    };
    function say(text, kind = '') { message.textContent = text; message.className = `tournament-message ${kind}`; }
    function idMap(t) { return Object.fromEntries((t?.participants || []).map((p) => [p.id, p])); }
    async function apiGet() {
        const headers = token ? { 'X-Tournament-Token': token } : {};
        const response = await fetch('?api=tournament-state', { headers, credentials: 'same-origin', cache: 'no-store' });
        const data = await response.json(); if (!response.ok || !data.ok) throw new Error(data.error || 'Unable to load tournament.');
        snapshot = data; return data;
    }
    async function apiPost(action, fields = {}, fileForm = null) {
        const headers = { 'X-CSRF-Token': csrf };
        if (token) headers['X-Tournament-Token'] = token;
        let body;
        if (fileForm) { body = fileForm; body.set('action', action); }
        else { headers['Content-Type'] = 'application/json'; body = JSON.stringify({ action, ...fields }); }
        const response = await fetch('?api=tournament-action', { method: 'POST', headers, credentials: 'same-origin', body });
        const data = await response.json().catch(() => ({}));
        if (!response.ok || !data.ok) throw new Error(data.error || 'Tournament request failed.');
        if (data.state) snapshot = data.state;
        else await apiGet();
        render();
        return data;
    }
    function makeRegisterForm() {
        return `<section class="card tournament-card"><span class="tournament-kicker">PLAYER ENTRY</span><h2>Register for this tournament</h2><p>Enter your maimai username. Your private player key is stored in this browser and identifies your submissions; save it if you need to submit from another device.</p><form id="tournament-register-form" class="tournament-form-grid"><label>Display name<input name="name" maxlength="40" required autocomplete="name"></label><label>maimai username<input name="username" maxlength="40" required autocomplete="nickname"></label><label>Optional contact<input name="contact" maxlength="120" autocomplete="email" placeholder="For organizer updates"></label><button type="submit" class="tournament-primary">Register</button></form></section>`;
    }
    function renderLeaderboard(t) {
        const rows = t.leaderboard || [];
        const qualifierSongs = t.settings?.qualificationSongLabels || ['Qualification song 1', 'Qualification song 2'];
        return `<section class="card tournament-card"><div class="tournament-section-heading"><div><span class="tournament-kicker">SELF-QUALIFICATION</span><h2>Leaderboard</h2></div><span class="tournament-count">${rows.length} registered</span></div><p class="tournament-muted">Qualification songs: <strong>${esc(qualifierSongs[0])}</strong> and <strong>${esc(qualifierSongs[1])}</strong>. Upload one screenshot per song; the best accepted score for each is added once both are recorded.</p><div class="tournament-table-wrap"><table class="tournament-table"><thead><tr><th>#</th><th>Player</th><th>maimai username</th><th>${esc(qualifierSongs[0])}</th><th>${esc(qualifierSongs[1])}</th><th>Total</th></tr></thead><tbody>${rows.length ? rows.map((r) => `<tr><td>${r.rank}</td><td>${esc(r.name)}</td><td>${esc(r.username)}</td><td>${num(r.scores?.[0])}</td><td>${num(r.scores?.[1])}</td><td class="tournament-score">${num(r.total)}</td></tr>`).join('') : '<tr><td colspan="6">No registrations yet.</td></tr>'}</tbody></table></div></section>`;
    }
    function renderSongs(t) {
        const candidates = t.candidateSongs || [];
        const drawn = t.eventSongs || [];
        let html = '';
        if (candidates.length) html += `<section class="card tournament-card"><span class="tournament-kicker">D-DAY SONG DRAW</span><h2>${candidates.length} random jacket candidates</h2><p class="tournament-muted">The candidate pool is shown as jackets only. The two selected songs reveal their title, displayed level, chart difficulty, and release version.</p><div class="tournament-jackets">${candidates.map((s) => `<div class="tournament-jacket"><img src="${esc(s.imageUrl)}" alt="Song jacket candidate" loading="lazy"></div>`).join('')}</div></section>`;
        if (drawn.length) html += `<section class="card tournament-card"><span class="tournament-kicker">SELECTED TOURNAMENT SONGS</span><h2>Two songs to play</h2><div class="tournament-song-grid">${drawn.map((s) => `<article class="tournament-song"><img src="${esc(s.imageUrl)}" alt="${esc(s.title)} jacket"><div><h3>${esc(s.title)}</h3><p class="tournament-song-level">Lv. ${esc(s.level)}</p><p>${esc(s.version)}</p></div></article>`).join('')}</div></section>`;
        return html;
    }
    function getMatchItems(t) {
        const items = [];
        (t.rounds || []).forEach((round) => round.forEach((match) => items.push(match)));
        if (t.thirdPlace) items.push(t.thirdPlace);
        return items;
    }
    function renderMatch(match, players, me) {
        const p1 = players[match.player1Id] || match.players?.[0];
        const p2 = players[match.player2Id] || match.players?.[1];
        const winner = players[match.winnerId];
        const scoreFor = (id) => match.scores?.[id]?.total;
        const progressFor = (id) => (match.scores?.[id]?.songs || []).filter((song) => song.score !== null && song.score !== undefined).length;
        const tieControls = isAdmin && match.status === 'awaiting_admin' ? `<div class="tournament-match-admin"><span>Scores tied—choose the winner</span><button data-admin-action="set-match-winner" data-match="${esc(match.id)}" data-winner="${esc(match.player1Id)}">${esc(p1?.username || p1?.name)}</button><button data-admin-action="set-match-winner" data-match="${esc(match.id)}" data-winner="${esc(match.player2Id)}">${esc(p2?.username || p2?.name)}</button></div>` : '';
        const self = me && [match.player1Id, match.player2Id].includes(me.id);
        const sentComplete = me && match.scores?.[me.id]?.complete;
        const contestant = (id, player) => `<div class="tournament-contestant ${match.winnerId === id ? 'is-winner' : ''}"><span>${esc(player?.username || (id ? 'Player' : 'Bye'))}</span><b>${num(scoreFor(id))}</b><small>${progressFor(id)}/2 songs</small></div>`;
        return `<article class="tournament-match"><div class="tournament-match-title">${esc(match.round === '3rd place' ? 'Third-place battle' : `Round ${match.round} · Match ${Number(match.index || 0) + 1}`)}</div>${contestant(match.player1Id, p1)}${contestant(match.player2Id, p2)}<div class="tournament-match-status">${esc(match.status === 'bye' ? 'BYE — advances' : match.status === 'complete' ? `Winner: ${winner?.username || winner?.name || 'decided'}` : match.status === 'awaiting_admin' ? 'Tie · organizer decision needed' : match.status === 'ready' ? 'Upload one screenshot per song; total is combined after both.' : 'Waiting for previous match')}</div>${self && match.status === 'ready' && !sentComplete ? `<small>You are in this match. Submit one result at a time using match “${esc(match.id)}”.</small>` : ''}${tieControls}</article>`;
    }
    function renderGroups(t, players) {
        if (!t.groups?.length) return '';
        return `<section class="card tournament-card"><span class="tournament-kicker">32-PLAYER PRELIMINARY</span><h2>Groups of four</h2><p class="tournament-muted">After all qualified players submit scores for the two selected songs, the top eight by total score advance regardless of group.</p><div class="tournament-group-grid">${t.groups.map((g) => `<article class="tournament-group"><h3>Group ${esc(g.name)}</h3><ol>${(g.players || []).map((p) => `<li>${esc(p.username || p.name)}</li>`).join('')}</ol></article>`).join('')}</div></section>`;
    }
    function renderBracket(t, players, me) {
        if (!t.rounds?.length) return '';
        return `<section class="card tournament-card"><span class="tournament-kicker">KNOCKOUT</span><h2>Bracket</h2><p class="tournament-muted">Match winners advance. When the bracket has semifinals, the two semifinal losers play the third-place battle. Preliminary qualifiers are randomly shuffled into quarter-final matchups.</p><div class="tournament-round-grid">${t.rounds.map((round, i) => `<section class="tournament-round"><h3>${i === t.rounds.length - 1 ? 'Final' : i === t.rounds.length - 2 ? 'Semi-finals' : `Round ${i + 1}`}</h3>${round.map((m) => renderMatch(m, players, me)).join('')}</section>`).join('')}</div>${t.thirdPlace ? `<h3 class="tournament-third-heading">Third-place battle</h3>${renderMatch(t.thirdPlace, players, me)}` : ''}${t.champion ? `<div class="tournament-champion">Champion: ${esc(t.champion.username || t.champion.name)}</div>` : ''}</section>`;
    }
    function renderStageProgress() {
        const progress = snapshot?.stageProgress;
        if (!snapshot?.participant || !progress?.songResults?.length) return '';
        const completed = progress.songResults.filter((song) => song.score !== null && song.score !== undefined).length;
        const rows = progress.songResults.map((song) => `<li><span>${esc(song.title)}${song.level ? ` · Lv. ${esc(song.level)}` : ''}</span><strong>${num(song.score)}</strong></li>`).join('');
        return `<section class="card tournament-card tournament-progress"><span class="tournament-kicker">YOUR STAGE PROGRESS</span><h3>${completed}/2 songs recorded</h3><ul>${rows}</ul><p class="tournament-muted">${progress.complete ? `Combined total: ${num(progress.total)}` : 'Your stage total appears after both song results are accepted.'}</p></section>`;
    }
    function renderUploadExample() {
        return `<figure class="tournament-upload-guide"><div class="tournament-upload-guide-placeholder" role="img" aria-label="Square placeholder for a correct-versus-incorrect score submission example"><div class="tournament-upload-guide-correct"><strong>Correct submission</strong></div><div class="tournament-upload-guide-incorrect"><strong>Incorrect submission</strong></div><p>1:1 example image placeholder</p></div><figcaption>Correct vs. incorrect submission guide — image coming soon.</figcaption></figure>`;
    }
    function renderUpload(t, me) {
        if (!me) return '';
        const kind = t.status === 'open' ? (Number(t.submissionCloseAt) * 1000 >= Date.now() ? 'qualification' : '') : t.status === 'preliminary' ? 'preliminary' : t.status === 'bracket' ? 'match' : '';
        if (!kind) return '';
        const ddayReady = (t.eventSongs || []).length === 2;
        const targets = kind === 'qualification'
            ? (t.settings?.qualificationSongLabels || ['Qualification song 1', 'Qualification song 2']).map((title) => ({ title, level: '' }))
            : (t.eventSongs || []).map((song) => ({ title: song.title, level: song.level }));
        const songPrompt = targets.length ? `Required songs for this stage: ${targets.map((song) => `${esc(song.title)}${song.level ? ` (Lv. ${esc(song.level)})` : ''}`).join(' and ')}.` : '';
        let matchOptions = ''; let hasOpenMatch = true;
        if (kind === 'match') {
            const options = getMatchItems(t).filter((m) => m.status === 'ready' && [m.player1Id, m.player2Id].includes(me.id) && !m.scores?.[me.id]?.complete);
            hasOpenMatch = options.length > 0;
            matchOptions = `<label>Your match<select name="matchId" ${options.length ? 'required' : 'disabled'}>${options.length ? options.map((m) => `<option value="${esc(m.id)}">${esc(m.round === '3rd place' ? 'Third-place battle' : `Round ${m.round} match ${m.index + 1}`)}</option>`).join('') : '<option>No open match</option>'}</select></label>`;
        }
        const canSubmit = kind === 'qualification' || (ddayReady && kind === 'preliminary') || (ddayReady && kind === 'match' && hasOpenMatch);
        const warning = kind === 'match' && ddayReady && !hasOpenMatch ? 'You do not have an open match result to submit right now.' : 'The organizer needs to reveal the two D-Day songs before preliminary or match submissions can be uploaded.';
        return `<section class="card tournament-card"><span class="tournament-kicker">SCORE SUBMISSION</span><h2>${kind === 'qualification' ? 'Submit a qualification song result' : kind === 'preliminary' ? 'Submit a preliminary song result' : 'Submit a match song result'}</h2><p class="tournament-muted">${esc(songPrompt)} Submit one screenshot for one song at a time. It must clearly show your registered maimai username, song title, displayed chart level, and the main achievement percentage under ACHIEVEMENT.</p>${renderUploadExample()}${canSubmit ? `<form id="tournament-upload-form" class="tournament-form-grid" data-kind="${kind}"><label>One song-result screenshot<input type="file" name="screenshot" accept="image/jpeg,image/png,image/webp" required></label>${matchOptions}<button type="submit" class="tournament-primary">Upload one song result</button></form>` : `<p class="tournament-warning">${esc(warning)}</p>`}</section>`;
    }
    function renderAdminPending() {
        const rows = snapshot?.adminPending || [];
        if (!rows.length) return '<p class="tournament-muted">No OCR submissions need review.</p>';
        return `<section class="tournament-pending"><h3>OCR review queue</h3><p class="tournament-muted">Screenshots are stored privately only while a result awaits review and are deleted after acceptance or rejection. Older pending items may not have a preview. Confirm the registered username against the screenshot, then correct the song title, chart level, and one score if needed.</p>${rows.map((s) => `<article class="tournament-review" data-submission="${esc(s.id)}">${s.imageUrl ? `<div class="tournament-review-image"><img src="${esc(s.imageUrl)}" alt="Submitted score screenshot for ${esc(s.participant)}" loading="lazy"><a href="${esc(s.imageUrl)}" target="_blank" rel="noopener">Open submitted screenshot</a></div>` : '<div class="tournament-review-image tournament-muted">No stored screenshot preview.</div>'}<div class="tournament-review-data"><strong>${esc(s.participant)} · ${esc(s.kind)}</strong><p>Username: OCR read ${esc(s.ocrUsername || '(not read)')} · registered ${esc(s.participant)} · ${s.usernameMatches ? 'matched' : 'not matched'}<br>OCR title: ${esc(s.songTitle || '(not matched)')} · level ${esc(s.songLevel || '(not read)')} · score ${num(s.score)}% · confidence ${Math.round(Number(s.ocrConfidence || 0) * 100)}%</p><pre>${esc(s.ocrText || 'No text extracted')}</pre><div class="tournament-review-scores"><label>Song title<input type="text" value="${esc(s.songTitle || '')}" required></label><label>Chart level<input type="text" value="${esc(s.songLevel || '')}" placeholder="14+" required></label><label>Achievement %<input type="number" min="0" max="101" step="0.0001" value="${esc(s.score ?? '')}" required></label><button data-review="accept">Accept corrected result</button><button data-review="reject" class="tournament-danger">Reject</button></div></div></article>`).join('')}</section>`;
    }
    function render() {
        const t = snapshot?.tournament;
        const createForm = document.getElementById('tournament-create-form');
        const activePanel = document.getElementById('tournament-admin-active');
        if (!t) {
            if (createForm) createForm.hidden = !isAdmin;
            if (activePanel) activePanel.hidden = true;
            content.innerHTML = isAdmin ? '<section class="card tournament-card"><h2>No active tournament</h2><p>Create a tournament in Organizer Tools below.</p></section>' : '<section class="card tournament-card"><h2>No active tournament</h2><p>The organizer has not opened registration yet.</p></section>';
            return;
        }
        if (createForm) createForm.hidden = true;
        if (activePanel) activePanel.hidden = false;
        const players = idMap(t); const me = snapshot.participant;
        const drawButton = document.getElementById('tournament-draw-candidates');
        const drawHint = document.getElementById('tournament-candidate-draw-hint');
        if (isAdmin && drawButton) {
            const registrants = (t.participants || []).length;
            const wanted = candidateDrawCount(registrants);
            const drawn = t.candidateSongs || [];
            const alreadyDrawn = drawn.length > 0 || (t.eventSongs || []).length > 0;
            drawButton.disabled = registrants < 2 || alreadyDrawn;
            drawButton.textContent = alreadyDrawn ? `${drawn.length || wanted} candidates already drawn` : registrants < 2 ? 'Draw candidates (requires 2 players)' : `Draw ${wanted} song-jacket candidates`;
            if (drawHint) drawHint.textContent = registrants < 2
                ? 'At least two players must register. Candidate drawing does not require the deadline to pass or qualifiers to be frozen.'
                : alreadyDrawn
                    ? 'The candidate draw is saved and cannot be rerolled.'
                    : `${registrants} registered: this draw will select ${wanted} candidates. It is available before the deadline and before qualifiers are frozen.`;
        }
        const deadlineText = date(t.submissionCloseAt);
        const extensionHistory = (t.deadlineExtensions || []).length ? `<p class="tournament-muted">Deadline extended ${(t.deadlineExtensions || []).length} time(s).</p>` : '';
        const status = t.status === 'open' ? (Number(t.submissionCloseAt) * 1000 >= Date.now() ? 'Registration and self-qualification are open' : 'Deadline passed · organizer can extend or freeze qualifiers') : t.status === 'preliminary' ? '32-player preliminary is active' : t.status === 'bracket' ? 'Knockout bracket is active' : t.status === 'complete' ? 'Tournament complete' : 'Qualification closed';
        const admin = isAdmin ? `<section class="card tournament-card"><div class="tournament-section-heading"><div><span class="tournament-kicker">ORGANIZER CONTROLS</span><h2>${esc(t.title)}</h2></div><span class="tournament-status">${esc(t.status)}</span></div><p>${esc(status)}</p><p class="tournament-muted">Submissions close: <strong>${esc(deadlineText)}</strong></p>${extensionHistory}</section>` : '';
        content.innerHTML = `<section class="card tournament-hero"><div><span class="tournament-kicker">${esc(t.month || '')} · MAIMAI DX</span><h2>${esc(t.title)}</h2><p>${esc(status)}</p></div><div class="tournament-deadline"><small>Submission deadline</small><strong>${esc(deadlineText)}</strong></div></section>${admin}${me ? `<section class="tournament-player-banner"><span>Registered as <strong>${esc(me.username)}</strong></span><button type="button" id="tournament-copy-token">Copy player key</button></section>${renderStageProgress()}` : (t.status === 'open' && Number(t.submissionCloseAt) * 1000 >= Date.now() ? makeRegisterForm() : '')}${renderSongs(t)}${renderUpload(t, me)}${renderLeaderboard(t)}${renderGroups(t, players)}${renderBracket(t, players, me)}${t.champion ? '' : ''}`;
        const review = document.getElementById('tournament-review-list'); if (review) review.innerHTML = renderAdminPending();
        const deadlineInput = document.querySelector('#tournament-extend-form input[name="deadline"]');
        if (deadlineInput && !deadlineInput.value) deadlineInput.value = wibDateTimeInput(t.submissionCloseAt);
        const qualificationSongsForm = document.getElementById('tournament-qualification-songs-form');
        if (qualificationSongsForm) {
            const labels = t.settings?.qualificationSongLabels || ['', ''];
            qualificationSongsForm.elements.namedItem('qualificationSong1').value = labels[0] || '';
            qualificationSongsForm.elements.namedItem('qualificationSong2').value = labels[1] || '';
        }
    }
    document.addEventListener('submit', async (event) => {
        if (event.target.id === 'tournament-register-form') {
            event.preventDefault(); const form = new FormData(event.target);
            try { const result = await apiPost('register', Object.fromEntries(form.entries())); token = result.result.token; localStorage.setItem(tokenKey, token); say('Registration saved. Keep your player key safe.'); await apiGet(); render(); }
            catch (error) { say(error.message, 'is-error'); }
        }
        if (event.target.id === 'tournament-upload-form') {
            event.preventDefault(); const form = new FormData(event.target); const kind = event.target.dataset.kind;
            const uploadButton = event.target.querySelector('button[type="submit"]');
            if (uploadButton?.disabled) return;
            if (uploadButton) uploadButton.disabled = true;
            form.set('kind', kind);
            try {
                say('Processing this screenshot temporarily and reading one song result…');
                const result = await apiPost('submit-score', {}, form); const sub = result.submission || {};
                if (sub.status === 'accepted') {
                    const progress = result.state?.stageProgress || snapshot?.stageProgress;
                    const suffix = progress?.complete ? ` Both song results recorded; combined total: ${num(progress.total)}.` : ` ${progress?.songResults?.filter((song) => song.score !== null && song.score !== undefined).length || 0}/2 song results recorded so far.`;
                    say(`Accepted: ${sub.songTitle || 'song result'}${sub.songLevel ? ` · Lv. ${sub.songLevel}` : ''} — ${num(sub.score)}%.${suffix}`, 'is-success');
                } else say(`Upload sent to organizer review. OCR read username: ${sub.ocrUsername || '(not read)'}${sub.usernameMatches ? ' (matched)' : ' (not matched)'}, title: ${sub.songTitle || '(not read)'}, level: ${sub.songLevel || '(not read)'}, achievement: ${num(sub.score)}%.`);
            }
            catch (error) { say(error.message, 'is-error'); }
            finally { if (uploadButton) uploadButton.disabled = false; }
        }
        if (event.target.id === 'tournament-create-form') {
            event.preventDefault(); const values = Object.fromEntries(new FormData(event.target).entries());
            try { await apiPost('create-tournament', values); say('Tournament created.'); }
            catch (error) { say(error.message, 'is-error'); }
        }
        if (event.target.id === 'tournament-extend-form') {
            event.preventDefault(); const values = Object.fromEntries(new FormData(event.target).entries());
            try { await apiPost('extend-deadline', values); say('Submission deadline extended.'); }
            catch (error) { say(error.message, 'is-error'); }
        }
        if (event.target.id === 'tournament-qualification-songs-form') {
            event.preventDefault(); const values = Object.fromEntries(new FormData(event.target).entries());
            try { await apiPost('update-qualification-songs', values); say('Qualification songs updated. Existing registrations and scores were kept.'); }
            catch (error) { say(error.message, 'is-error'); }
        }
        if (event.target.id === 'tournament-delete-form') {
            event.preventDefault();
            const form = event.target; const confirmation = new FormData(form).get('confirmation'); const button = form.querySelector('button[type="submit"]');
            if (button?.disabled) return;
            if (button) button.disabled = true;
            try { await apiPost('delete-tournament', { confirmation }); say('Tournament deleted. You can create and launch the next edition.'); }
            catch (error) { say(error.message, 'is-error'); }
            finally { if (button) button.disabled = false; }
        }
    });
    document.addEventListener('click', async (event) => {
        const adminButton = event.target.closest('[data-admin-action]');
        if (adminButton) {
            const action = adminButton.dataset.adminAction;
            try {
                if (action === 'set-match-winner') await apiPost(action, { matchId: adminButton.dataset.match, winnerId: adminButton.dataset.winner });
                else await apiPost(action);
                say('Tournament state updated.');
            } catch (error) { say(error.message, 'is-error'); }
            return;
        }
        const reviewButton = event.target.closest('[data-review]');
        if (reviewButton) {
            const card = reviewButton.closest('[data-submission]'); const inputs = [...card.querySelectorAll('.tournament-review-scores input')];
            const accept = reviewButton.dataset.review === 'accept';
            const [titleInput, levelInput, scoreInput] = inputs;
            if (accept && (inputs.length !== 3 || !titleInput.value.trim() || !levelInput.value.trim() || scoreInput.value.trim() === '' || !Number.isFinite(Number(scoreInput.value)) || Number(scoreInput.value) < 0 || Number(scoreInput.value) > 101)) { say('Enter a valid song title, displayed level, and achievement percentage from 0 to 101.', 'is-error'); return; }
            try { await apiPost('review-submission', { submissionId: card.dataset.submission, accept, songTitle: accept ? titleInput.value.trim() : '', songLevel: accept ? levelInput.value.trim() : '', score: accept ? Number(scoreInput.value) : null }); say(accept ? 'Song result accepted.' : 'Submission rejected.'); }
            catch (error) { say(error.message, 'is-error'); }
            return;
        }
        if (event.target.id === 'tournament-copy-token') {
            try { await navigator.clipboard.writeText(token); say('Player key copied.'); }
            catch { say(`Player key: ${token}`, 'is-error'); }
        }
    });
    async function start() {
        try { await apiGet(); render(); say('Tournament data loaded.'); }
        catch (error) { say(error.message, 'is-error'); }
    }
    start();
    window.setInterval(start, 30000);
})();
