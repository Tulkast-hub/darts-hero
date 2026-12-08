<?php
declare(strict_types=1);

// Phase 2B.2: event setup and editing. Included after db($config) in src/routes.php.
$tcPath = norm_path((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
if ($tcPath !== '/team-challenge' && !str_starts_with($tcPath, '/team-challenge/')) {
    return;
}

function tc_query(PDO $pdo, string $sql, array $params = []): PDOStatement {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function tc_fail(int $status, string $message): never {
    throw new RuntimeException($message, $status);
}
function tc_name(array $body, int $max): string {
    $name = $body['name'] ?? null;
    if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > $max) {
        tc_fail(422, 'Invalid name');
    }
    return trim($name);
}
function tc_int(array $body, string $key, int $default, int $min, int $max): int {
    $value = $body[$key] ?? $default;
    if (!is_int($value) || $value < $min || $value > $max) {
        tc_fail(422, 'Invalid ' . $key);
    }
    return $value;
}
function tc_admin_event(PDO $pdo, int $eventId, int $uid, bool $lock = false): array {
    $event = tc_query($pdo, 'SELECT * FROM dh_tc_events WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$eventId])->fetch();
    if (!$event) tc_fail(404, 'Event not found');
    if (!tc_query($pdo, "SELECT id FROM dh_tc_access WHERE event_id=? AND user_id=? AND role='admin' AND revoked_at IS NULL", [$eventId,$uid])->fetch()) {
        tc_fail(403, 'Event administrator required');
    }
    return $event;
}
function tc_draft(array $event): void {
    if (!in_array($event['status'], ['draft','ready'], true)) tc_fail(409, 'Setup changes require a draft or ready event');
}
function tc_log(PDO $pdo, int $eventId, int $uid, string $action, array $details, ?int $teamId = null): void {
    tc_query($pdo, 'INSERT INTO dh_tc_event_log (event_id,team_id,actor_user_id,action,details) VALUES (?,?,?,?,?)', [$eventId,$teamId,$uid,$action,json_encode($details, JSON_THROW_ON_ERROR)]);
}
function tc_team(PDO $pdo, int $teamId): array {
    $team = tc_query($pdo, 'SELECT * FROM dh_tc_teams WHERE id=?', [$teamId])->fetch();
    if (!$team) tc_fail(404, 'Team not found');
    return $team;
}
function tc_setup(PDO $pdo, int $eventId): array {
    return [
        'event' => tc_query($pdo,'SELECT * FROM dh_tc_events WHERE id=?',[$eventId])->fetch(),
        'teams' => tc_query($pdo,'SELECT * FROM dh_tc_teams WHERE event_id=? ORDER BY id',[$eventId])->fetchAll(),
        'players' => tc_query($pdo,'SELECT p.* FROM dh_tc_players p JOIN dh_tc_teams t ON t.id=p.team_id WHERE t.event_id=? ORDER BY p.id',[$eventId])->fetchAll(),
        'effect_types' => tc_query($pdo,'SELECT * FROM dh_tc_effect_types WHERE event_id=? ORDER BY id',[$eventId])->fetchAll(),
    ];
}
function tc_money(array $body, string $key): ?string {
    $v = $body[$key] ?? null;
    if ($v === null || $v === '') return null;
    if (!is_string($v) || !preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,2})?$/D', $v)) {
        tc_fail(422, 'Invalid ' . $key . ' (use a non-negative decimal with at most two decimal places)');
    }
    return $v;
}
function tc_limit(array $body, string $key): ?int {
    if (($body[$key] ?? null) === null) return null;
    return tc_int($body,$key,1,1,1000000);
}
function tc_editable_identity(array $event): void {
    if (!in_array($event['status'], ['draft','ready','live','paused'], true)) tc_fail(409,'Event is closed');
}
function tc_player(PDO $pdo, int $playerId): array {
    $player = tc_query($pdo,'SELECT p.*, t.event_id FROM dh_tc_players p JOIN dh_tc_teams t ON t.id=p.team_id WHERE p.id=?',[$playerId])->fetch();
    if (!$player) tc_fail(404,'Player not found');
    return $player;
}
function tc_setup_done(PDO $pdo, int $eventId): never {
    $data = tc_setup($pdo,$eventId);
    $pdo->commit();
    json_out(200,['ok'=>true]+$data);
    exit;
}
try {
    header('Cache-Control: no-store');
    if (route('GET','/team-challenge/health')) json_out(200,['ok'=>true,'module'=>'team-challenge','phase'=>'setup']);
    $user = auth_user($pdo,$config);
    if (!$user) tc_fail(401,'Not authenticated');
    $uid = (int)$user['id'];
    $pdo->exec("SET time_zone = '+00:00'");
    // Require JSON for mutations; cross-origin form submissions must not mutate state.
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (in_array($method,['POST','PATCH'],true)) {
        if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') tc_fail(415,'JSON required');
        $body = read_json_body();
    }
    if (route('POST','/team-challenge/admin/events')) {
        $allowed = $config['team_challenge']['creator_user_ids'] ?? [];
        if (!is_array($allowed) || !in_array($uid,$allowed,true)) tc_fail(403,'Event creator permission required');
        $name = tc_name($body,160);
        $start = tc_int($body,'starting_score',100001,2,10000000);
        $duration = tc_int($body,'turn_seconds',300,1,3600);
        $protected = tc_int($body,'protected_score',1001,2,10000000);
        $cooldown = tc_int($body,'cooldown_seconds',600,0,86400);
        if ($protected > $start) tc_fail(422,'Protected score cannot exceed starting score');
        $pdo->beginTransaction();
        tc_query($pdo,'INSERT INTO dh_tc_events (name,starting_score,turn_seconds,protected_score) VALUES (?,?,?,?)',[$name,$start,$duration,$protected]);
        $id=(int)$pdo->lastInsertId();
        tc_query($pdo,"INSERT INTO dh_tc_access (event_id,user_id,role) VALUES (?,?,'admin')",[$id,$uid]);
        foreach ([['boost','BOOST','1000',1000,0],['freeze','FREEZE','FREEZE',0,120],['swap','SWAP','SWAP',0,0]] as [$key,$label,$suffix,$points,$seconds]) {
            tc_query($pdo,'INSERT INTO dh_tc_effect_types (event_id,effect_key,label,code_suffix,points_value,duration_seconds,cooldown_seconds) VALUES (?,?,?,?,?,?,?)',[$id,$key,$label,$suffix,$points,$seconds,$cooldown]);
        }
        tc_log($pdo,$id,$uid,'event.created',['starting_score'=>$start]);
        $data=tc_setup($pdo,$id); $pdo->commit(); json_out(201,['ok'=>true]+$data);
    }
    if (route('GET','/team-challenge/admin/events')) {
        $events=tc_query($pdo,"SELECT e.* FROM dh_tc_events e JOIN dh_tc_access a ON a.event_id=e.id WHERE a.user_id=? AND a.role='admin' AND a.revoked_at IS NULL ORDER BY e.id DESC",[$uid])->fetchAll();
        json_out(200,['ok'=>true,'events'=>$events]);
    }
    if (route_param('GET','#^/team-challenge/admin/events/([0-9]+)$#',$m)) {
        $id=(int)$m[1]; tc_admin_event($pdo,$id,$uid); json_out(200,['ok'=>true]+tc_setup($pdo,$id));
    }
    if (route_param('POST','#^/team-challenge/admin/events/([0-9]+)/teams$#',$m)) {
        $id=(int)$m[1]; $name=tc_name($body,120); $color=$body['color'] ?? '#2563eb';
        if (!is_string($color)||!preg_match('/^#[0-9a-fA-F]{6}$/D',$color)) tc_fail(422,'Invalid color');
        $pdo->beginTransaction(); $event=tc_admin_event($pdo,$id,$uid,true); tc_draft($event);
        tc_query($pdo,'INSERT INTO dh_tc_teams (event_id,name,color,remaining_score) VALUES (?,?,?,?)',[$id,$name,$color,$event['starting_score']]);
        $teamId=(int)$pdo->lastInsertId(); tc_log($pdo,$id,$uid,'team.created',['name'=>$name],$teamId);
        $pdo->commit(); json_out(201,['ok'=>true,'team_id'=>$teamId]);
    }
    if (route_param('POST','#^/team-challenge/admin/teams/([0-9]+)/players$#',$m)) {
        $teamId=(int)$m[1]; $name=tc_name($body,120); $team=tc_team($pdo,$teamId); $id=(int)$team['event_id'];
        $pdo->beginTransaction(); tc_draft(tc_admin_event($pdo,$id,$uid,true));
        tc_query($pdo,'INSERT INTO dh_tc_players (team_id,name) VALUES (?,?)',[$teamId,$name]);
        $playerId=(int)$pdo->lastInsertId(); tc_log($pdo,$id,$uid,'player.created',['player_id'=>$playerId,'name'=>$name],$teamId);
        $pdo->commit(); json_out(201,['ok'=>true,'player_id'=>$playerId]);
    }
    // POST action endpoints intentionally match the existing API CORS allowlist.
    if (route_param('POST','#^/team-challenge/admin/events/([0-9]+)/update$#',$m)) {
        $id=(int)$m[1];
        $pdo->beginTransaction(); $event=tc_admin_event($pdo,$id,$uid,true); tc_draft($event);
        $name=tc_name($body,160);
        $start=tc_int($body,'starting_score',(int)$event['starting_score'],2,10000000);
        $duration=tc_int($body,'turn_seconds',(int)$event['turn_seconds'],1,3600);
        $protected=tc_int($body,'protected_score',(int)$event['protected_score'],2,10000000);
        if ($protected > $start) tc_fail(422,'Protected score cannot exceed starting score');
        $goal=tc_money($body,'fundraising_goal');
        if ($event['started_at'] !== null) tc_fail(409,'Event has already started');
        if ($start !== (int)$event['starting_score']) {
            if (tc_query($pdo,'SELECT r.id FROM dh_tc_rotations r JOIN dh_tc_teams t ON t.id=r.team_id WHERE t.event_id=? LIMIT 1',[$id])->fetch()) tc_fail(409,'Cannot reset a score after rotations exist');
            tc_query($pdo,'UPDATE dh_tc_teams SET remaining_score=? WHERE event_id=?',[$start,$id]);
        }
        tc_query($pdo,'UPDATE dh_tc_events SET name=?,starting_score=?,turn_seconds=?,protected_score=?,fundraising_goal=? WHERE id=?',[$name,$start,$duration,$protected,$goal,$id]);
        tc_log($pdo,$id,$uid,'event.updated',['name'=>$name,'starting_score'=>$start,'turn_seconds'=>$duration,'protected_score'=>$protected,'fundraising_goal'=>$goal]);
        tc_setup_done($pdo,$id);
    }
    if (route_param('POST','#^/team-challenge/admin/teams/([0-9]+)/update$#',$m)) {
        $teamId=(int)$m[1]; $team=tc_team($pdo,$teamId); $id=(int)$team['event_id'];
        $pdo->beginTransaction(); tc_editable_identity(tc_admin_event($pdo,$id,$uid,true));
        $name=tc_name($body,120); $color=$body['color'] ?? null;
        if (!is_string($color)||!preg_match('/^#[0-9a-fA-F]{6}$/D',$color)) tc_fail(422,'Invalid color');
        tc_query($pdo,'UPDATE dh_tc_teams SET name=?,color=? WHERE id=?',[$name,$color,$teamId]);
        tc_log($pdo,$id,$uid,'team.updated',['name'=>$name,'color'=>$color],$teamId);
        tc_setup_done($pdo,$id);
    }
    if (route_param('POST','#^/team-challenge/admin/players/([0-9]+)/(rename|remove|replace|reactivate)$#',$m)) {
        $playerId=(int)$m[1]; $action=$m[2]; $player=tc_player($pdo,$playerId);
        $id=(int)$player['event_id']; $teamId=(int)$player['team_id'];
        $pdo->beginTransaction(); $event=tc_admin_event($pdo,$id,$uid,true);
        $player=tc_player($pdo,$playerId);
        if ($action === 'rename') {
            tc_editable_identity($event); $name=tc_name($body,120);
            tc_query($pdo,'UPDATE dh_tc_players SET name=? WHERE id=?',[$name,$playerId]);
            $details=['player_id'=>$playerId,'name'=>$name];
        } else {
            tc_draft($event);
            if ($event['started_at'] !== null) tc_fail(409,'Live roster changes require the rotation engine');
            $active=(int)$player['is_active'] === 1;
            if ($action === 'reactivate') {
                if ($active) tc_fail(409,'Player is already active');
                // Do not reintroduce a replaced player as an extra roster member accidentally.
                if (tc_query($pdo,'SELECT id FROM dh_tc_players WHERE replaces_player_id=? AND is_active=1',[$playerId])->fetch()) tc_fail(409,'Active replacement exists');
                tc_query($pdo,'UPDATE dh_tc_players SET is_active=1,deactivated_at=NULL WHERE id=?',[$playerId]);
                $details=['player_id'=>$playerId];
            } else {
                if (!$active) tc_fail(409,'Player is already inactive');
                tc_query($pdo,'UPDATE dh_tc_players SET is_active=0,deactivated_at=UTC_TIMESTAMP(6) WHERE id=?',[$playerId]);
                $details=['player_id'=>$playerId];
                if ($action === 'replace') {
                    $name=tc_name($body,120);
                    tc_query($pdo,'INSERT INTO dh_tc_players (team_id,name,replaces_player_id) VALUES (?,?,?)',[$teamId,$name,$playerId]);
                    $details['replacement_id']=(int)$pdo->lastInsertId(); $details['name']=$name;
                }
            }
        }
        tc_log($pdo,$id,$uid,'player.'.$action,$details,$teamId);
        tc_setup_done($pdo,$id);
    }
    if (route_param('POST','#^/team-challenge/admin/effects/([0-9]+)/update$#',$m)) {
        $effectId=(int)$m[1];
        $effect=tc_query($pdo,'SELECT * FROM dh_tc_effect_types WHERE id=?',[$effectId])->fetch();
        if (!$effect) tc_fail(404,'Effect type not found');
        $id=(int)$effect['event_id'];
        $pdo->beginTransaction(); tc_draft(tc_admin_event($pdo,$id,$uid,true));
        $enabled=tc_int($body,'enabled',(int)$effect['enabled'],0,1);
        $price=tc_money($body,'donation_price');
        $points=$effect['effect_key']==='boost' ? tc_int($body,'points_value',(int)$effect['points_value'],1,10000000) : 0;
        $seconds=$effect['effect_key']==='freeze' ? tc_int($body,'duration_seconds',(int)$effect['duration_seconds'],1,3600) : 0;
        $cooldown=tc_int($body,'cooldown_seconds',(int)$effect['cooldown_seconds'],0,86400);
        $teamLimit=tc_limit($body,'max_uses_per_team'); $turnLimit=tc_limit($body,'max_uses_per_turn');
        // Keep the BOOST code suffix aligned with its configurable value.
        $suffix=$effect['effect_key']==='boost' ? (string)$points : $effect['code_suffix'];
        tc_query($pdo,'UPDATE dh_tc_effect_types SET enabled=?,donation_price=?,points_value=?,duration_seconds=?,cooldown_seconds=?,max_uses_per_team=?,max_uses_per_turn=?,code_suffix=? WHERE id=?',[$enabled,$price,$points,$seconds,$cooldown,$teamLimit,$turnLimit,$suffix,$effectId]);
        tc_log($pdo,$id,$uid,'effect_type.updated',['effect_type_id'=>$effectId,'enabled'=>$enabled,'donation_price'=>$price,'points_value'=>$points,'duration_seconds'=>$seconds,'cooldown_seconds'=>$cooldown,'max_uses_per_team'=>$teamLimit,'max_uses_per_turn'=>$turnLimit]);
        tc_setup_done($pdo,$id);
    }
    tc_fail(404,'Team Challenge route not found');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $status=$e instanceof RuntimeException && in_array($e->getCode(),[401,403,404,409,415,422],true) ? $e->getCode() : 500;
    if ($status===500) error_log('Team Challenge: '.$e->getMessage());
    json_out($status,['error'=>$status===500?'Team Challenge request failed':$e->getMessage()]);
}
