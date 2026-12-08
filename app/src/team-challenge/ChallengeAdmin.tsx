import { useEffect, useRef, useState, type FormEvent } from 'react';
import { apiFetch } from '../api';
import './admin.css';

type Id = number | string;
type EventRow = { id: Id; name: string; status: string; starting_score: number; turn_seconds: number; protected_score: number; currency: string; fundraising_goal: string | null };
type Team = { id: Id; name: string; color: string; remaining_score: number };
type Player = { id: Id; team_id: Id; name: string; is_active: number | string };
type Effect = { id: Id; label: string; effect_key: string; enabled: number; points_value: number; duration_seconds: number; cooldown_seconds: number; donation_price: string | null; max_uses_per_team: number | null; max_uses_per_turn: number | null; code_suffix: string };
type Setup = { event: EventRow; teams: Team[]; players: Player[]; effect_types: Effect[] };
const base = '/team-challenge/admin';
const post = <T,>(path: string, body: object) => apiFetch<T>(base + path, { method: 'POST', body: JSON.stringify(body) });
const fmt = (n: number) => Number(n).toLocaleString('en-US');

export default function ChallengeAdmin() {
  const [events, setEvents] = useState<EventRow[]>([]);
  const [setup, setSetup] = useState<Setup | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [creating, setCreating] = useState(false);
  const [name, setName] = useState('');
  const [start, setStart] = useState('100001');
  const [duration, setDuration] = useState('5');
  const [protectedScore, setProtectedScore] = useState('1001');
  const [cooldown, setCooldown] = useState('10');
  const [teamName, setTeamName] = useState('');
  const [color, setColor] = useState('#2563eb');
  const [playerNames, setPlayerNames] = useState<Record<string, string>>({});
  const lock = useRef(false);
  async function loadList() {
    const data = await apiFetch<{ events: EventRow[] }>(base + '/events');
    setEvents(data.events);
    return data.events;
  }
  async function loadEvent(id: Id) {
    const data = await apiFetch<Setup>(base + '/events/' + id);
    setSetup(data);
  }
  async function run(action: () => Promise<void>) {
    if (lock.current) return;
    lock.current = true; setBusy(true); setError(''); setNotice('');
    try { await action(); } catch (e) { setError(e instanceof Error ? e.message : String(e)); }
    finally { lock.current = false; setBusy(false); }
  }
  useEffect(() => { void run(async () => { const rows = await loadList(); if (rows.length) await loadEvent(rows[0].id); }); }, []);
  function createEvent(e: FormEvent) {
    e.preventDefault();
    void run(async () => {
      const starting_score = Number(start), turn_seconds = Number(duration) * 60, protected_score = Number(protectedScore), cooldown_seconds = Number(cooldown) * 60;
      if (![starting_score, turn_seconds, protected_score, cooldown_seconds].every(Number.isInteger) || protected_score > starting_score) throw new Error('Use whole values and keep the protected score at or below the starting score.');
      const data = await post<Setup>('/events', { name: name.trim(), starting_score, turn_seconds, protected_score, cooldown_seconds });
      setSetup(data); setCreating(false); setName(''); setNotice('Event created.'); await loadList();
    });
  }
  function addTeam(e: FormEvent) {
    e.preventDefault(); if (!setup) return; const id = setup.event.id;
    void run(async () => { await post('/events/' + id + '/teams', { name: teamName.trim(), color }); setTeamName(''); setNotice('Team created.'); await loadEvent(id); });
  }
  function addPlayer(e: FormEvent, team: Team) {
    e.preventDefault(); if (!setup) return; const id = setup.event.id;
    void run(async () => { await post('/teams/' + team.id + '/players', { name: (playerNames[team.id] || '').trim() }); setPlayerNames(old => ({ ...old, [team.id]: '' })); setNotice('Player added.'); await loadEvent(id); });
  }
  function update(path: string, body: object, message: string, refreshList = false) {
    void run(async () => {
      const data = await post<Setup>(path, body);
      setSetup(data); setNotice(message);
      if (refreshList) await loadList();
    });
  }
  function formData(e: FormEvent<HTMLFormElement>) {
    e.preventDefault(); return new FormData(e.currentTarget);
  }
  const val = (f: FormData, k: string) => String(f.get(k) ?? '').trim();
  const nullableInt = (f: FormData, k: string) => val(f,k) === '' ? null : Number(val(f,k));
  const editable = setup && ['draft', 'ready'].includes(setup.event.status);
  const identityEditable = setup && ['draft', 'ready', 'live', 'paused'].includes(setup.event.status);
  return <div className="tc-admin">
    <header className="tc-heading"><div><h1>Team Challenge Admin</h1><p>Charity event setup</p></div><button type="button" disabled={busy} onClick={() => setCreating(v => !v)}>{creating ? 'Close form' : '+ New event'}</button></header>
    {error && <p role="alert" className="tc-error">{error}</p>}
    {notice && <p role="status" className="tc-notice">{notice}</p>}
    {busy && <p role="status">Working…</p>}
    <section className="tc-panel"><h2>Events</h2><div className="tc-row"><label>Choose event<select disabled={busy} value={setup ? String(setup.event.id) : ''} onChange={e => { const id = e.target.value; if (id) void run(() => loadEvent(id)); }}><option value="" disabled>Select event</option>{events.map(event => <option key={event.id} value={event.id}>{event.name} ({event.status})</option>)}</select></label><button type="button" disabled={busy} onClick={() => void run(async () => { const rows = await loadList(); const id = setup?.event.id ?? rows[0]?.id; if (id) await loadEvent(id); })}>Refresh</button></div>{!events.length && <p>No events available.</p>}</section>
    {creating && <section className="tc-panel"><h2>Create event</h2><form onSubmit={createEvent}><fieldset disabled={busy}><label>Event name<input required maxLength={160} value={name} onChange={e => setName(e.target.value)} /></label><div className="tc-grid"><label>Starting score<input type="number" required min={2} max={10000000} value={start} onChange={e => setStart(e.target.value)} /></label><label>Turn duration (minutes)<input type="number" required min={1} max={60} value={duration} onChange={e => setDuration(e.target.value)} /></label><label>Protected score<input type="number" required min={2} max={10000000} value={protectedScore} onChange={e => setProtectedScore(e.target.value)} /></label><label>Effect cooldown (minutes)<input type="number" required min={0} max={1440} value={cooldown} onChange={e => setCooldown(e.target.value)} /></label></div><button className="tc-primary" type="submit">Create event</button></fieldset></form></section>}
    {setup && <>
      <section className="tc-panel"><div className="tc-heading"><h2>{setup.event.name}</h2><span className="tc-status">{setup.event.status}</span></div><div className="tc-grid tc-metrics"><div>Starting score<strong>{fmt(setup.event.starting_score)}</strong></div><div>Turn duration<strong>{setup.event.turn_seconds / 60} min</strong></div><div>Protected score<strong>{fmt(setup.event.protected_score)}</strong></div><div>Active players<strong>{setup.players.filter(p => Number(p.is_active) === 1).length}</strong></div></div>
      {setup.event.fundraising_goal != null && <p>Fundraising goal: {setup.event.fundraising_goal} {setup.event.currency}</p>}
      {editable && <details className="tc-edit" key={JSON.stringify(setup.event)}><summary>Edit event settings</summary><form onSubmit={e => { const f=formData(e); if (!window.confirm('Save event settings? Changing the starting score also updates every team’s remaining score.')) return; update('/events/'+setup.event.id+'/update', {name:val(f,'name'), starting_score:Number(val(f,'starting_score')), turn_seconds:Number(val(f,'turn_seconds')), protected_score:Number(val(f,'protected_score')), fundraising_goal:val(f,'fundraising_goal') || null}, 'Event settings saved.', true); }}><fieldset disabled={busy}>
      <label>Event name<input name="name" required maxLength={160} defaultValue={setup.event.name}/></label><div className="tc-grid">
      <label>Starting score<input name="starting_score" type="number" required min={2} max={10000000} defaultValue={setup.event.starting_score}/></label>
      <label>Turn duration (seconds)<input name="turn_seconds" type="number" required min={1} max={3600} defaultValue={setup.event.turn_seconds}/></label>
      <label>Protected score<input name="protected_score" type="number" required min={2} max={10000000} defaultValue={setup.event.protected_score}/></label>
      <label>Fundraising goal ({setup.event.currency})<input name="fundraising_goal" type="number" min={0} max="999999999999.99" step="0.01" defaultValue={setup.event.fundraising_goal ?? ''} placeholder="Optional"/></label></div>
      <button className="tc-primary" type="submit">Save event settings</button></fieldset></form></details>}
      </section>
      <section className="tc-panel"><h2>Teams &amp; players ({setup.teams.length})</h2>{editable && <form onSubmit={addTeam}><fieldset disabled={busy} className="tc-row"><label>Team name<input required maxLength={120} value={teamName} onChange={e => setTeamName(e.target.value)} /></label><label className="tc-color">Color<input type="color" value={color} onChange={e => setColor(e.target.value)} /></label><button type="submit" className="tc-primary">Add team</button></fieldset></form>}
      {!setup.teams.length && <p>No teams yet.</p>}
      {setup.teams.map(team => <article className="tc-team" key={team.id} style={{ borderLeftColor: team.color }}>
        <div className="tc-heading"><h3>{team.name}</h3><strong>{fmt(team.remaining_score)}</strong></div>
        {identityEditable && <details className="tc-edit" key={JSON.stringify(team)}><summary>Edit team</summary><form onSubmit={e => {const f=formData(e);update('/teams/'+team.id+'/update',{name:val(f,'name'),color:val(f,'color')},'Team updated.');}}><fieldset disabled={busy} className="tc-row"><label>Team name<input name="name" required maxLength={120} defaultValue={team.name}/></label><label className="tc-color">Color<input type="color" name="color" defaultValue={team.color}/></label><button type="submit">Save team</button></fieldset></form></details>}
        <div className="tc-roster">{setup.players.filter(p => String(p.team_id) === String(team.id)).map(p => <div className="tc-player" key={p.id}>
          <div className="tc-heading"><strong>{p.name}</strong><span className="tc-status">{Number(p.is_active)===1?'Active':'Inactive'}</span></div>
          {identityEditable && <details className="tc-edit" key={JSON.stringify(p)}><summary>Rename player</summary><form onSubmit={e=>{const f=formData(e);update('/players/'+p.id+'/rename',{name:val(f,'name')},'Player renamed.');}}><fieldset disabled={busy} className="tc-row"><label>Player name<input name="name" required maxLength={120} defaultValue={p.name}/></label><button type="submit">Save name</button></fieldset></form></details>}
          {editable && (Number(p.is_active)===1 ? <><details className="tc-edit"><summary>Replace player</summary><form onSubmit={e=>{const f=formData(e);if(window.confirm('Replace '+p.name+' with '+val(f,'name')+'?'))update('/players/'+p.id+'/replace',{name:val(f,'name')},'Player replaced.');}}><fieldset disabled={busy} className="tc-row"><label>Replacement name<input name="name" required maxLength={120}/></label><button type="submit">Replace</button></fieldset></form></details><button type="button" className="tc-danger" disabled={busy} onClick={()=>{if(window.confirm('Remove '+p.name+' from the active roster? Their record will be retained.'))update('/players/'+p.id+'/remove',{},'Player removed.');}}>Remove player</button></> : <button type="button" disabled={busy} onClick={()=>update('/players/'+p.id+'/reactivate',{},'Player reactivated.')}>Reactivate player</button>)}
        </div>)}</div>
        {editable && <form onSubmit={e => addPlayer(e, team)}><fieldset disabled={busy} className="tc-row"><label>Player name<input required maxLength={120} value={playerNames[team.id] || ''} onChange={e => setPlayerNames(old => ({ ...old, [team.id]: e.target.value }))} /></label><button type="submit">Add player</button></fieldset></form>}
      </article>)}</section>
      <section className="tc-panel"><h2>Donation effects</h2>{setup.effect_types.map(effect => <article className="tc-effect-card" key={effect.id}><div className="tc-effect"><div><strong>{effect.label}</strong><p>{effect.effect_key === 'boost' ? `−${fmt(effect.points_value)} points` : effect.effect_key === 'freeze' ? `${effect.duration_seconds / 60} min freeze` : 'Forced player change'}</p><small>Code suffix: {effect.code_suffix}</small></div><div>{effect.cooldown_seconds / 60} min cooldown<br/><small>{Number(effect.enabled) ? 'Enabled' : 'Disabled'} · {effect.donation_price == null ? 'Price not set' : `${effect.donation_price} ${setup.event.currency}`}</small><br/><small>Team limit: {effect.max_uses_per_team ?? 'Unlimited'} · Turn limit: {effect.max_uses_per_turn ?? 'Unlimited'}</small></div></div>
      {editable && <details className="tc-edit" key={JSON.stringify(effect)}><summary>Edit {effect.label}</summary><form onSubmit={e=>{const f=formData(e);update('/effects/'+effect.id+'/update',{enabled:f.has('enabled')?1:0, donation_price:val(f,'donation_price') || null,points_value:effect.effect_key==='boost'?Number(val(f,'points_value')):0,duration_seconds:effect.effect_key==='freeze'?Number(val(f,'duration_seconds')):0,cooldown_seconds:Number(val(f,'cooldown_seconds')),max_uses_per_team:nullableInt(f,'max_uses_per_team'),max_uses_per_turn:nullableInt(f,'max_uses_per_turn')},effect.label+' settings saved.');}}><fieldset disabled={busy}>
        <label className="tc-check"><input name="enabled" type="checkbox" defaultChecked={Number(effect.enabled)===1}/> Enabled</label><div className="tc-grid">
        <label>Donation price ({setup.event.currency})<input name="donation_price" type="number" min={0} max="999999999999.99" step="0.01" defaultValue={effect.donation_price ?? ''} placeholder="Optional"/></label>
        {effect.effect_key==='boost' && <label>Points deducted<input name="points_value" type="number" required min={1} max={10000000} defaultValue={effect.points_value}/></label>}
        {effect.effect_key==='freeze' && <label>Freeze duration (seconds)<input name="duration_seconds" type="number" required min={1} max={3600} defaultValue={effect.duration_seconds}/></label>}
        <label>Cooldown (seconds)<input name="cooldown_seconds" type="number" required min={0} max={86400} defaultValue={effect.cooldown_seconds}/></label>
        <label>Maximum uses per team<input name="max_uses_per_team" type="number" min={1} max={1000000} defaultValue={effect.max_uses_per_team ?? ''} placeholder="Unlimited"/></label>
        <label>Maximum uses per turn<input name="max_uses_per_turn" type="number" min={1} max={1000000} defaultValue={effect.max_uses_per_turn ?? ''} placeholder="Unlimited"/></label></div><button type="submit" className="tc-primary">Save {effect.label}</button></fieldset></form></details>}
      </article>)}</section>
      <p className="tc-note">Setup only. Event start, live roster changes, scoring and donation activation will be added with the game engine.</p>
    </>}
  </div>;
}
