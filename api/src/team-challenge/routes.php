<?php
declare(strict_types=1);

// Phase 2A: event setup only. Included after db($config) in src/routes.php.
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
    tc_fail(404,'Team Challenge route not found');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $status=$e instanceof RuntimeException && in_array($e->getCode(),[401,403,404,409,415,422],true) ? $e->getCode() : 500;
    if ($status===500) error_log('Team Challenge: '.$e->getMessage());
    json_out($status,['error'=>$status===500?'Team Challenge request failed':$e->getMessage()]);
}
