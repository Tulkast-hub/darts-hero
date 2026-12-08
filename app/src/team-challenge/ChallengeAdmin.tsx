import { useEffect, useRef, useState, type FormEvent } from 'react';
import { apiFetch } from '../api';
import './admin.css';

type Id = number | string;
type EventRow = { id: Id; name: string; status: string; starting_score: number; turn_seconds: number; protected_score: number; currency: string };
type Team = { id: Id; name: string; color: string; remaining_score: number };
type Player = { id: Id; team_id: Id; name: string; is_active: number | string };
type Effect = { id: Id; label: string; effect_key: string; enabled: number; points_value: number; duration_seconds: number; cooldown_seconds: number; donation_price: string | null };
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
  const editable = setup && ['draft', 'ready'].includes(setup.event.status);
  return <div className="tc-admin">
    <header className="tc-heading"><div><h1>Team Challenge Admin</h1><p>Charity event setup</p></div><button type="button" disabled={busy} onClick={() => setCreating(v => !v)}>{creating ? 'Close form' : '+ New event'}</button></header>
    {error && <p role="alert" className="tc-error">{error}</p>}
    {notice && <p role="status" className="tc-notice">{notice}</p>}
    {busy && <p role="status">Working…</p>}
    <section className="tc-panel"><h2>Events</h2><div className="tc-row"><label>Choose event<select disabled={busy} value={setup ? String(setup.event.id) : ''} onChange={e => { const id = e.target.value; if (id) void run(() => loadEvent(id)); }}><option value="" disabled>Select event</option>{events.map(event => <option key={event.id} value={event.id}>{event.name} ({event.status})</option>)}</select></label><button type="button" disabled={busy} onClick={() => void run(async () => { const rows = await loadList(); const id = setup?.event.id ?? rows[0]?.id; if (id) await loadEvent(id); })}>Refresh</button></div>{!events.length && <p>No events available.</p>}</section>
    {creating && <section className="tc-panel"><h2>Create event</h2><form onSubmit={createEvent}><fieldset disabled={busy}><label>Event name<input required maxLength={160} value={name} onChange={e => setName(e.target.value)} /></label><div className="tc-grid"><label>Starting score<input type="number" required min={2} max={10000000} value={start} onChange={e => setStart(e.target.value)} /></label><label>Turn duration (minutes)<input type="number" required min={1} max={60} value={duration} onChange={e => setDuration(e.target.value)} /></label><label>Protected score<input type="number" required min={2} max={10000000} value={protectedScore} onChange={e => setProtectedScore(e.target.value)} /></label><label>Effect cooldown (minutes)<input type="number" required min={0} max={1440} value={cooldown} onChange={e => setCooldown(e.target.value)} /></label></div><button className="tc-primary" type="submit">Create event</button></fieldset></form></section>}
    {setup && <>
      <section className="tc-panel"><div className="tc-heading"><h2>{setup.event.name}</h2><span className="tc-status">{setup.event.status}</span></div><div className="tc-grid tc-metrics"><div>Starting score<strong>{fmt(setup.event.starting_score)}</strong></div><div>Turn duration<strong>{setup.event.turn_seconds / 60} min</strong></div><div>Protected score<strong>{fmt(setup.event.protected_score)}</strong></div><div>Active players<strong>{setup.players.filter(p => Number(p.is_active) === 1).length}</strong></div></div></section>
      <section className="tc-panel"><h2>Teams &amp; players ({setup.teams.length})</h2>{editable && <form onSubmit={addTeam}><fieldset disabled={busy} className="tc-row"><label>Team name<input required maxLength={120} value={teamName} onChange={e => setTeamName(e.target.value)} /></label><label className="tc-color">Color<input type="color" value={color} onChange={e => setColor(e.target.value)} /></label><button type="submit" className="tc-primary">Add team</button></fieldset></form>}
      {!setup.teams.length && <p>No teams yet.</p>}
      {setup.teams.map(team => <article className="tc-team" key={team.id} style={{ borderLeftColor: team.color }}><div className="tc-heading"><h3>{team.name}</h3><strong>{fmt(team.remaining_score)}</strong></div><ul>{setup.players.filter(p => String(p.team_id) === String(team.id)).map(p => <li key={p.id}>{p.name}{Number(p.is_active) !== 1 && ' (inactive)'}</li>)}</ul>{editable && <form onSubmit={e => addPlayer(e, team)}><fieldset disabled={busy} className="tc-row"><label>Player name<input required maxLength={120} value={playerNames[team.id] || ''} onChange={e => setPlayerNames(old => ({ ...old, [team.id]: e.target.value }))} /></label><button type="submit">Add player</button></fieldset></form>}</article>)}</section>
      <section className="tc-panel"><h2>Donation effects</h2>{setup.effect_types.map(effect => <div className="tc-effect" key={effect.id}><div><strong>{effect.label}</strong><p>{effect.effect_key === 'boost' ? `−${fmt(effect.points_value)} points` : effect.effect_key === 'freeze' ? `${effect.duration_seconds / 60} min freeze` : 'Forced player change'}</p></div><div>{effect.cooldown_seconds / 60} min cooldown<br/><small>{Number(effect.enabled) ? 'Enabled' : 'Disabled'} · {effect.donation_price == null ? 'Price not set' : `${effect.donation_price} ${setup.event.currency}`}</small></div></div>)}</section>
      <p className="tc-note">Setup only. Editing existing records, starting the event and live controls will be added in the next phases.</p>
    </>}
  </div>;
}
