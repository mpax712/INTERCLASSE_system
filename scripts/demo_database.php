<?php
declare(strict_types=1);

// Internal CLI worker. Database credentials are read only from DATABASE_URL.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../services/GameScoreService.php';

const DEMO_TABLES = ['classes','users','user_modalities','events','event_modalities','event_group_advancement',
    'teams','players','matches','score_logs','occurrences','suggestions','class_standings',
    'class_modality_points','admin_operations','admin_operation_previews','app_sessions'];

function demo_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function demo_rows(string $sql, array $params = []): array {
    $stmt=db()->prepare($sql);$stmt->execute($params);return $stmt->fetchAll();
}
function demo_insert(string $table, array $data): int {
    demo_check(in_array($table,DEMO_TABLES,true),'Tabela inválida.');
    $columns=array_keys($data);
    foreach($columns as $c)demo_check((bool)preg_match('/^[a-z_]+$/',$c),'Coluna inválida.');
    $stmt=db()->prepare('INSERT INTO public.'.$table.' ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($data),'?')).') RETURNING id');
    $stmt->execute(array_values($data));return (int)$stmt->fetchColumn();
}
function demo_snapshot(bool $data=false): array {
    $actual=db()->query("SELECT table_name FROM information_schema.tables WHERE table_schema='public' AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $expected=DEMO_TABLES;sort($expected);demo_check($actual===$expected,'Esquema inesperado: revisar tabelas antes de continuar.');
    $out=['tables'=>[],'schema'=>demo_rows("SELECT table_name,column_name,data_type,udt_name,is_nullable,is_identity,identity_generation,column_default FROM information_schema.columns WHERE table_schema='public' ORDER BY table_name,ordinal_position")];
    $out['structure']=[
        'constraints'=>demo_rows("SELECT c.relname,k.conname,pg_get_constraintdef(k.oid) AS definition FROM pg_constraint k JOIN pg_class c ON c.oid=k.conrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' ORDER BY c.relname,k.conname"),
        'views'=>demo_rows("SELECT viewname,definition FROM pg_views WHERE schemaname='public' ORDER BY viewname"),
        'indexes'=>demo_rows("SELECT tablename,indexname,indexdef FROM pg_indexes WHERE schemaname='public' ORDER BY tablename,indexname"),
        'triggers'=>demo_rows("SELECT c.relname,t.tgname,pg_get_triggerdef(t.oid) AS definition FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND NOT t.tgisinternal ORDER BY c.relname,t.tgname"),
        'functions'=>demo_rows("SELECT p.proname,pg_get_functiondef(p.oid) AS definition FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='public' AND p.prokind='f' ORDER BY p.proname,pg_get_function_identity_arguments(p.oid)"),
        'rls'=>demo_rows("SELECT c.relname,c.relrowsecurity,c.relforcerowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname='public' AND c.relkind='r' ORDER BY c.relname"),
        'policies'=>demo_rows("SELECT tablename,policyname,permissive,roles,cmd,qual,with_check FROM pg_policies WHERE schemaname='public' ORDER BY tablename,policyname"),
    ];
    // PostgreSQL 17 may deparse a varchar[] -> text[] CHECK cast per element
    // after a dump/restore. Normalize only this equivalent array-literal form.
    $literal="'(?:''|[^'])*'::character varying";
    foreach($out['structure']['constraints'] as &$constraint){
        $constraint['definition']=preg_replace_callback('/\(ARRAY\[((?:'.$literal.')(?:,\s*'.$literal.')*)\]\)::text\[\]/',
            static fn(array $m):string=>'ARRAY['.preg_replace('/('.$literal.')/','($1)::text',$m[1]).']',$constraint['definition']);
    }
    unset($constraint);
    foreach(DEMO_TABLES as $table){
        $rows=demo_rows('SELECT to_jsonb(t)::text AS row FROM public.'.$table.' t ORDER BY id');
        $hash=hash_init('sha256');foreach($rows as $row)hash_update($hash,$row['row']."\n");
        $out['tables'][$table]=['count'=>count($rows),'sha256'=>hash_final($hash)];
        if($data)$out['data'][$table]=array_map(static fn(array $r):array=>json_decode($r['row'],true,512,JSON_THROW_ON_ERROR),$rows);
    }
    return $out;
}
function demo_json(mixed $data): string { return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); }

function demo_finish(int $id, string $status='encerrada'): void {
    $m=demo_rows('SELECT * FROM matches WHERE id=?',[$id])[0];
    demo_check($m['home_team_id'] && $m['away_team_id'],'Partida sem participantes.');
    $home=mt_rand(0,1)===1;$h=$home?mt_rand(2,6):mt_rand(0,1);$a=$home?mt_rand(0,1):mt_rand(2,6);
    $score=default_score_data($m['modality']);
    if($m['modality']==='volei'){
        $h=$home?2:0;$a=$home?0:2;
        $score=['sets'=>[['home'=>$home?25:15,'away'=>$home?15:25],['home'=>$home?25:18,'away'=>$home?18:25]],'home_sets'=>$h,'away_sets'=>$a];
    }elseif($m['modality']==='basquete'){
        $h=$home?64:48;$a=$home?48:64;
        $score=['quarters'=>array_fill(0,4,['home'=>intdiv($h,4),'away'=>intdiv($a,4)])];
    }elseif($m['modality']==='clash_royale'){
        $h=$home?1:0;$a=$home?0:1;
        $score=['battles'=>[['home_crowns'=>$home?3:1,'away_crowns'=>$home?1:3,'winner'=>$home?'home':'away','tiebreak'=>false]]];
    }elseif($m['modality']==='xadrez'){
        $h=$home?1:0;$a=$home?0:1;$score['winner']=$home?'home':'away';
        $score['bracket_home_player_id']=$m['home_player_id'];$score['bracket_away_player_id']=$m['away_player_id'];
    }elseif($m['modality']==='fifa'){
        $score=['decided_by'=>'regular','penalties'=>null];
    }else{$score=['home'=>$h,'away'=>$a];}
    if($status==='wo'){
        $award=match($m['modality']){'clash_royale','xadrez'=>1,'volei'=>2,'basquete'=>20,default=>3};
        $h=$home?$award:0;$a=$home?0:$award;$score['wo']=true;
        if($m['modality']==='clash_royale')$score['battles']=[];
    }
    $finished=in_array($status,['encerrada','wo'],true);
    $winnerTeam=$finished?$m[$home?'home_team_id':'away_team_id']:null;
    $winnerPlayer=$finished?$m[$home?'home_player_id':'away_player_id']:null;
    db()->prepare('UPDATE matches SET home_score=?,away_score=?,score_data=?,status=?,winner_team_id=?,winner_player_id=?,version=version+1 WHERE id=?')->execute([$h,$a,demo_json($score),$status,$winnerTeam,$winnerPlayer,$id]);
    demo_insert('score_logs',['match_id'=>$id,'user_id'=>1,'action'=>'demo_result','description'=>'Resultado inteiramente fictício para demonstração.','old_home_score'=>0,'old_away_score'=>0,'new_home_score'=>$h,'new_away_score'=>$a,'old_status'=>'agendada','new_status'=>$status,'new_score_data'=>demo_json($score),'request_id'=>'demo_20261020_'.str_pad((string)$id,20,'0',STR_PAD_LEFT)]);
}

function demo_knockout(int $event,string $modality,array $players,bool $complete): void {
    $capacity=2;while($capacity<count($players))$capacity*=2;
    $byes=$capacity-count($players);$nodes=[];$p=0;
    for($i=0;$i<$capacity/2;$i++){
        $nodes[]=['player'=>$players[$p++],'source'=>null];
        $nodes[]=$i<$byes?null:['player'=>$players[$p++],'source'=>null];
    }
    $order=500;$finished=0;
    while(count($nodes)>1){
        $stage=match(count($nodes)){32=>'dezesseis_avos',16=>'oitavas',8=>'quartas',4=>'semifinal',default=>'final'};
        $next=[];
        for($i=0;$i<count($nodes);$i+=2){
            $h=$nodes[$i];$a=$nodes[$i+1];if(!$h||!$a){$next[]=$h?:$a;continue;}
            $hp=$h['player'];$ap=$a['player'];$score=default_score_data($modality);
            if($modality==='clash_royale')$score=['battles'=>[]];
            if($modality==='xadrez')$score+=['bracket_home_player_id'=>$hp['id']??null,'bracket_away_player_id'=>$ap['id']??null];
            $id=demo_insert('matches',['event_id'=>$event,'modality'=>$modality,'gender'=>'masculino','stage'=>$stage,'home_team_id'=>$hp['team_id']??null,'away_team_id'=>$ap['team_id']??null,'home_player_id'=>$hp['id']??null,'away_player_id'=>$ap['id']??null,'home_source_match_id'=>$h['source'],'away_source_match_id'=>$a['source'],'score_data'=>demo_json($score),'rules_snapshot'=>game_is_new_modality($modality)?demo_json(game_event_rules($event,$modality)):null,'sort_order'=>$order++,'starts_at'=>'2026-10-20 14:00:00','place'=>'Arena fictícia de jogos']);
            $winner=null;
            if($hp && $ap && ($complete || $finished<3)){
                demo_finish($id,(!$complete && $finished===0)?'wo':'encerrada');$finished++;
                $winnerId=demo_rows('SELECT winner_player_id FROM matches WHERE id=?',[$id])[0]['winner_player_id'];
                $winner=$winnerId===$hp['id']?$hp:$ap;
            }elseif($hp && $ap && $finished===3){demo_finish($id,'em_andamento');$finished++;}
            $next[]=['player'=>$winner,'source'=>$id];
        }
        $nodes=$next;
    }
}

function demo_seed(int $seed): array {
    demo_check(str_starts_with((string)db()->query('SELECT current_database()')->fetchColumn(),'interclasse_demo_'),'Geração permitida somente em banco local interclasse_demo_*.');
    foreach(demo_snapshot()['tables'] as $t=>$s)demo_check($s['count']===0,'A geração exige tabelas vazias.');
    mt_srand($seed);$credentials=[];$classes=[];$representatives=[];
    for($i=1;$i<=12;$i++)$classes[]=demo_insert('classes',['name'=>'DEMO '.str_pad((string)$i,2,'0',STR_PAD_LEFT)]);
    $passwords=[];
    $addUser=static function(string $name,string $email,string $role,?int $class=null)use(&$credentials,&$passwords):int{
        $password=bin2hex(random_bytes(12));$hash=password_hash($password,PASSWORD_DEFAULT);
        $id=demo_insert('users',['name'=>$name,'email'=>$email,'password_hash'=>$hash,'role'=>$role,'class_id'=>$class,'representative_gender'=>$role==='representante'?'masculino':null]);
        $credentials[]=['id'=>$id,'name'=>$name,'email'=>$email,'role'=>$role,'password'=>$password];return $id;
    };
    $admin=$addUser('Administrador de demonstração','admin@demo.invalid','admin');demo_check($admin===1,'Identidade inicial inesperada.');
    foreach(array_keys(modality_definitions()) as $index=>$mod){$uid=$addUser('Professor Demo '.($index+1),'professor'.($index+1).'@demo.invalid','professor');demo_insert('user_modalities',['user_id'=>$uid,'modality'=>$mod]);}
    foreach($classes as $i=>$class)$representatives[]=$addUser('Representante Demo '.($i+1),'representante'.($i+1).'@demo.invalid','representante',$class);
    $definitions=[
        ['Festival Demo — Rascunho','rascunho',['handbol','fifa','clash_royale']],
        ['Festival Demo — Inscrições','inscricoes',['handbol','fifa','clash_royale']],
        ['Festival Demo — Esportes ao vivo','em_andamento',['futsal','volei','basquete']],
        ['Festival Demo — Jogos e Handbol','em_andamento',['handbol','fifa','clash_royale']],
        ['Festival Demo — Desafios concluídos','encerrado',['queimada','cubo_magico','xadrez','quiz']],
        ['Festival Demo — Edição arquivada','encerrado',['futsal','fifa','clash_royale']],
    ];
    foreach($definitions as $eventIndex=>[$name,$state,$modalities]){
        $eid=demo_insert('events',['name'=>$name,'description'=>'Base totalmente fictícia para demonstração e teste de volume.','created_by'=>$admin,'status'=>$state,'start_date'=>'2026-10-20','end_date'=>'2026-10-25','place'=>'Escola Modelo Fictícia','group_count'=>6,'roster_edit_until'=>'2026-12-31 23:59:59','archived'=>$eventIndex===5?1:0,'archived_at'=>$eventIndex===5?'2026-10-20 18:00:00':null,'archived_by'=>$eventIndex===5?$admin:null]);
        foreach($modalities as $mod){
            $collective=in_array($mod,['futsal','handbol','queimada','volei','basquete'],true);
            $gender=$collective && in_array($eventIndex,[1,2],true)?'feminino':'masculino';
            $format=$collective||in_array($mod,['quiz','cubo_magico'],true)?'round_robin':($mod==='fifa'?'groups':'simple');
            $rules=modality_definition($mod)['rules']??[];if($mod==='clash_royale')$rules['best_of']=1;
            demo_insert('event_modalities',['event_id'=>$eid,'modality'=>$mod,'score_type'=>score_type_for_modality($mod),'max_players_per_team'=>$collective?5:2,'bracket_type'=>$format,'rules_json'=>demo_json($rules),'set_best_of'=>$mod==='volei'?3:null,'set_points'=>$mod==='volei'?25:null,'quarters_count'=>$mod==='basquete'?4:null]);
            $allPlayers=[];
            foreach($classes as $i=>$class){
                $className='DEMO '.str_pad((string)($i+1),2,'0',STR_PAD_LEFT);
                $tid=demo_insert('teams',['event_id'=>$eid,'modality'=>$mod,'name'=>$className.' · '.modality_label($mod),'class_name'=>$className,'gender'=>$gender,'group_name'=>'','representative_id'=>$representatives[$i],'representative_name'=>'Representante Demo '.($i+1)]);
                for($j=1;$j<=($collective?5:2);$j++){
                    $pid=demo_insert('players',['team_id'=>$tid,'name'=>'Atleta Demo '.$eid.'-'.$mod.'-'.($i+1).'-'.$j,'email'=>'atleta.'.$eid.'.'.$mod.'.'.($i+1).'.'.$j.'@demo.invalid','birth_date'=>'2009-05-15','jersey_number'=>$j]);
                    $allPlayers[]=['id'=>$pid,'team_id'=>$tid,'name'=>'Atleta Demo '.$eid.'-'.$mod.'-'.($i+1).'-'.$j];
                }
            }
            if($eventIndex<2)continue;
            $complete=$state==='encerrado';
            if($collective){
                generate_round_robin_matches($eid,$mod,'2026-10-20 08:00:00','Quadra fictícia',$gender);
                foreach(demo_rows('SELECT id FROM matches WHERE event_id=? AND modality=? ORDER BY id',[$eid,$mod]) as $i=>$m){
                    if($complete || $i<40)demo_finish($m['id'],$i===0?'wo':'encerrada');
                    elseif($i===40)demo_finish($m['id'],'em_andamento');
                }
            }elseif(in_array($mod,['quiz','cubo_magico'],true)){
                generate_round_robin_matches($eid,$mod,'2026-10-20 10:00:00','Sala fictícia',$gender);
                $m=demo_rows('SELECT * FROM matches WHERE event_id=? AND modality=?',[$eid,$mod])[0];$data=json_decode($m['score_data'],true);$winner=null;
                if($mod==='quiz'){
                    foreach($data['team_ids'] as $i=>$tid)$data['scores'][$tid]=120-$i*5;
                    $winner=$data['team_ids'][0];
                }else{
                    foreach($data['player_ids'] as $i=>$pid){$data['player_attempts'][$pid]=[15+$i,16+$i,17+$i];$data['player_averages'][$pid]=16+$i;}
                }
                db()->prepare("UPDATE matches SET score_data=?,status='encerrada',winner_team_id=?,version=1 WHERE id=?")->execute([demo_json($data),$winner,$m['id']]);
                demo_insert('score_logs',['match_id'=>$m['id'],'user_id'=>1,'action'=>'demo_result','description'=>'Desafio coletivo fictício concluído.','old_status'=>'agendada','new_status'=>'encerrada','new_score_data'=>demo_json($data),'request_id'=>'demo_collective_'.$m['id']]);
            }else{
                if($mod==='fifa'){
                    foreach($allPlayers as $i=>$p)db()->prepare('UPDATE players SET group_name=? WHERE id=?')->execute([chr(65+intdiv($i,4)),$p['id']]);
                    game_generate_groups($eid,$mod);
                    foreach(demo_rows("SELECT id FROM matches WHERE event_id=? AND modality=? AND stage='grupo' ORDER BY id",[$eid,$mod]) as $m)demo_finish($m['id']);
                    $qualified=[];
                    foreach(range('A','F') as $group){
                        $ranks=game_group_standings($eid,$mod,$group);
                        foreach(array_slice($ranks,0,2) as $rank)$qualified[]=array_values(array_filter($allPlayers,static fn(array $p):bool=>$p['id']===$rank['player_id']))[0];
                    }
                    $allPlayers=$qualified;
                }
                demo_knockout($eid,$mod,$allPlayers,$complete);
            }
            if(game_is_new_modality($mod))game_recalculate_class_points($eid,$mod);else calculate_class_points($eid,$mod,$gender);
        }
    }
    // Historical participant labels are stored independently of current rosters.
    $teams=array_column(demo_rows('SELECT id,name,class_name FROM teams'),null,'id');
    $players=array_column(demo_rows('SELECT id,name,team_id FROM players'),null,'id');
    foreach(demo_rows('SELECT * FROM matches') as $m){
        $snapshot=[];foreach(['home','away'] as $side){$team=$teams[$m[$side.'_team_id']]??[];$player=$players[$m[$side.'_player_id']]??[];$snapshot[$side]=['player_id'=>$m[$side.'_player_id'],'team_id'=>$m[$side.'_team_id'],'name'=>$player['name']??$team['name']??null,'class_name'=>$team['class_name']??null];}
        db()->prepare('UPDATE matches SET participant_snapshot=? WHERE id=?')->execute([demo_json($snapshot),$m['id']]);
    }
    foreach(array_slice(demo_rows("SELECT * FROM matches WHERE status='encerrada' AND home_team_id IS NOT NULL ORDER BY id"),0,18) as $m){
        demo_insert('occurrences',['event_id'=>$m['event_id'],'match_id'=>$m['id'],'team_id'=>$m['home_team_id'],'target_type'=>'team','title'=>'Ocorrência fictícia de organização','description'=>'Exemplo demonstrativo sem penalidade esportiva.','action_text'=>'Orientação de demonstração registrada.','created_by'=>1,'points_deducted'=>0]);
    }
    foreach(['nova','em_analise','resolvida','arquivada'] as $state)for($i=1;$i<=6;$i++)demo_insert('suggestions',['user_id'=>2,'type'=>'melhoria','title'=>'Sugestão fictícia '.$state.' '.$i,'description'=>'Exemplo de sugestão para testar filtros e paginação.','status'=>$state]);
    return ['credentials'=>$credentials,'seed'=>$seed,'snapshot'=>demo_snapshot()];
}

function demo_verify(): array {
    demo_check(count(demo_rows('SELECT id FROM classes'))===12,'Esperadas 12 turmas.');
    demo_check(count(demo_rows('SELECT id FROM users'))===23,'Esperados 23 usuários.');
    demo_check(demo_rows('SELECT role,COUNT(*) AS total FROM users GROUP BY role ORDER BY role')===[['role'=>'admin','total'=>1],['role'=>'professor','total'=>10],['role'=>'representante','total'=>12]],'Distribuição de perfis incorreta.');
    demo_check(count(demo_rows('SELECT id FROM events'))===6,'Esperados 6 eventos.');
    demo_check(count(demo_rows('SELECT id FROM players'))===744,'Esperados 744 jogadores.');
    demo_check(count(demo_rows('SELECT id FROM teams'))===228,'Esperadas 228 equipes.');
    demo_check(count(demo_rows('SELECT id FROM matches'))>500,'Esperados mais de 500 jogos.');
    demo_check(!demo_rows("SELECT id FROM users WHERE email NOT LIKE '%@demo.invalid'"),'Usuário não fictício encontrado.');
    demo_check(!demo_rows("SELECT id FROM players WHERE email NOT LIKE '%@demo.invalid' OR name NOT LIKE 'Atleta Demo %'"),'Jogador não fictício encontrado.');
    foreach(['app_sessions','admin_operations','admin_operation_previews'] as $table)demo_check(!demo_rows('SELECT id FROM '.$table),'Estado administrativo antigo no modelo.');
    demo_check(!demo_rows('SELECT cs.id FROM class_standings cs WHERE total_points<>(SELECT COALESCE(SUM(points),0) FROM class_modality_points p WHERE p.class_standings_id=cs.id)'),'Pontuação inconsistente.');
    demo_check(!demo_rows("SELECT m.id FROM matches m JOIN events e ON e.id=m.event_id WHERE e.status='encerrado' AND m.status NOT IN ('encerrada','wo')"),'Evento encerrado com jogos pendentes.');
    $all=array_column(demo_rows('SELECT * FROM matches'),null,'id');
    foreach($all as $m){
        foreach(['home','away'] as $side){
            $source=$m[$side.'_source_match_id'];if($source)demo_check($all[$source]['winner_player_id']===$m[$side.'_player_id'] && $all[$source]['winner_team_id']===$m[$side.'_team_id'],'Origem incompatível: '.$m['id']);
        }
        if(in_array($m['status'],['encerrada','wo'],true) && $m['home_team_id'] && $m['away_team_id']){
            demo_check($m['home_score']!==$m['away_score'],'Empate inesperado em resultado fictício.');
            $side=$m['home_score']>$m['away_score']?'home':'away';
            demo_check($m['winner_team_id']===$m[$side.'_team_id'],'Vencedor incorreto.');
            if($m['home_player_id'])demo_check($m['winner_player_id']===$m[$side.'_player_id'],'Jogador vencedor incorreto.');
            if($m['modality']==='clash_royale' && $m['status']==='encerrada'){
                $wins=game_score_battles(json_decode($m['score_data'],true)['battles'],1);demo_check($wins['home']===$m['home_score'] && $wins['away']===$m['away_score'],'Coroas inválidas.');
            }
        }
    }
    return ['snapshot'=>demo_snapshot(),'statuses'=>demo_rows('SELECT status,COUNT(*) AS total FROM matches GROUP BY status ORDER BY status'),'events'=>demo_rows('SELECT id,name,status,archived FROM events ORDER BY id')];
}

function demo_replace(array $input): array {
    $pdo=db();$pdo->beginTransaction();
    try{
        $tables=DEMO_TABLES;$lock=$tables;sort($lock);
        $pdo->exec('LOCK TABLE '.implode(',',array_map(static fn(string $t):string=>'public.'.$t,$lock)).' IN ACCESS EXCLUSIVE MODE');
        $before=demo_snapshot();
        if(isset($input['expected']))demo_check($before===$input['expected'],'O banco mudou desde o backup; substituição cancelada.');
        else foreach($before['tables'] as $s)demo_check($s['count']===0,'Destino não vazio; restauração recusada.');
        demo_check($before['schema']===$input['model']['schema'],'O esquema do modelo diverge do destino.');
        demo_check($before['structure']===$input['model']['structure'],'As restrições e views do modelo divergem do destino.');
        $pdo->exec('TRUNCATE '.implode(',',array_map(static fn(string $t):string=>'public.'.$t,$tables)));
        $sources=[];
        foreach($tables as $table){
            foreach(array_chunk($input['model']['data'][$table],100) as $chunk){
                $columns=array_keys($chunk[0]);$values=[];$groups=[];
                foreach($chunk as $row){
                    if($table==='matches')foreach(['home_source_match_id','away_source_match_id'] as $column){$sources[$row['id']][$column]=$row[$column];$row[$column]=null;}
                    foreach($columns as $column)$values[]=is_array($row[$column])?demo_json($row[$column]):$row[$column];
                    $groups[]='('.implode(',',array_fill(0,count($columns),'?')).')';
                }
                $pdo->prepare('INSERT INTO public.'.$table.' ('.implode(',',$columns).') VALUES '.implode(',',$groups))->execute($values);
            }
        }
        foreach(array_chunk($sources,200,true) as $chunk){
            $values=[];$groups=[];
            foreach($chunk as $id=>$source){$groups[]='(?::int,?::int,?::int)';array_push($values,$id,$source['home_source_match_id'],$source['away_source_match_id']);}
            $pdo->prepare('UPDATE matches m SET home_source_match_id=s.home_id,away_source_match_id=s.away_id FROM (VALUES '.implode(',',$groups).') AS s(id,home_id,away_id) WHERE m.id=s.id')->execute($values);
        }
        foreach($tables as $table){
            $sequence=$pdo->query("SELECT pg_get_serial_sequence('public.$table','id')")->fetchColumn();
            if($sequence){demo_check((bool)preg_match('/^[a-z_][a-z_0-9.]*$/',$sequence),'Sequência inválida.');$next=(int)$pdo->query('SELECT COALESCE(MAX(id),0)+1 FROM public.'.$table)->fetchColumn();$pdo->exec('ALTER SEQUENCE '.$sequence.' RESTART WITH '.$next);}
        }
        demo_verify();$after=demo_snapshot();
        foreach($input['model']['tables'] as $table=>$summary)demo_check($after['tables'][$table]===$summary,'Conteúdo importado diverge: '.$table);
        $pdo->commit();return ['committed'=>true,'snapshot'=>$after];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

try {
    $pdo=db();demo_check($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='pgsql','Use PostgreSQL.');$pdo->includeArchived=true;
    $pdo->exec("SET TIME ZONE 'UTC'");$pdo->exec("SET lock_timeout='10s'");$pdo->exec("SET statement_timeout='60s'");
    $command=$argv[1]??'';
    $result=match($command){
        'snapshot'=>demo_snapshot(in_array('--data',$argv,true)),
        'seed'=>demo_seed((int)($argv[2]??20261020)),
        'verify'=>demo_verify(),
        'replace'=>demo_replace(json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR)),
        default=>throw new RuntimeException('Uso interno: snapshot [--data], seed [semente], verify ou replace.'),
    };
    echo demo_json($result),PHP_EOL;
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);}
