<?php
declare(strict_types=1);

function hpf_cache_get(string $key, int $ttl, callable $loader): mixed {
    $dir = sys_get_temp_dir().'/hpf-club-live';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $file = $dir.'/'.sha1($key).'.json';
    if (is_file($file)) {
        $raw=@file_get_contents($file); $v=json_decode((string)$raw,true);
        $effectiveTtl=(is_array($v) && isset($v['status']) && $v['status']!=='ok') ? min(60,$ttl) : $ttl;
        if (is_array($v) && (time()-(int)@filemtime($file)) < $effectiveTtl) return $v;
    }
    $v=$loader();
    if (is_array($v)) @file_put_contents($file,json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),LOCK_EX);
    return is_array($v)?$v:[];
}
function hpf_http(string $url): string {
    if (function_exists('curl_init')) {
        $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,CURLOPT_USERAGENT=>'HPF-Club-Platform/20.31']);
        $r=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        return ($code>=200&&$code<300&&is_string($r))?$r:'';
    }
    $ctx=stream_context_create(['http'=>['timeout'=>8,'header'=>"User-Agent: HPF-Club-Platform/20.31\r\n"]]);
    $r=@file_get_contents($url,false,$ctx); return is_string($r)?$r:'';
}
function hpf_text(string $html): string { return trim(preg_replace('/\s+/u',' ',html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8'))??''); }
function hpf_norm(string $s): string {
    $s=mb_strtolower(hpf_text($s),'UTF-8');
    $s=str_replace(['ά','έ','ή','ί','ό','ύ','ώ','ϊ','ΐ','ϋ','ΰ'],['α','ε','η','ι','ο','υ','ω','ι','ι','υ','υ'],$s);
    return preg_replace('/[^\p{L}\p{N}]+/u','',$s)??$s;
}
function hpf_clean_team_name(string $name): string {
    $name=hpf_text($name);
    // Sports Leagues appends tiny W/L form markers (rendered as w/l text) inside the team cell.
    // Keep only the visible club name and strip only a trailing run of those markers.
    $name=preg_replace('/(?:\\s*[|·•]?\\s*[wWlL]){2,}\\s*$/u','',$name)??$name;
    $name=preg_replace('/\\s*[|·•]\\s*$/u','',$name)??$name;
    return trim(preg_replace('/\\s+/u',' ',$name)??$name);
}
function hpf_team_slug(string $name): string {
    $s=mb_strtolower(trim($name),'UTF-8');
    $s=preg_replace('/[^\p{L}\p{N}]+/u','-',$s)??$s; return trim($s,'-');
}
/** The Events Calendar API first; public events list fallback. Failures are NOT cached. */
function hpf_calendar(): array {
    $today=date('Y-m-d');
    $dir=sys_get_temp_dir().'/hpf-club-live';
    if(!is_dir($dir)) @mkdir($dir,0775,true);
    $cache=$dir.'/calendar-v2033-'.sha1($today).'.json';
    if(is_file($cache) && time()-(int)@filemtime($cache)<300){
        $saved=json_decode((string)@file_get_contents($cache),true);
        if(is_array($saved) && isset($saved['events'],$saved['status'])) return $saved;
    }
    $result=['events'=>[],'status'=>'unavailable','source'=>'none','checked_at'=>date('c')];
    $start=$today.' 00:00:00';
    $urls=[
        'https://hpf.gr/wp-json/tribe/events/v1/events?per_page=50&start_date='.rawurlencode($start),
        'https://hpf.gr/wp-json/tribe/events/v1/events?per_page=50&start_date='.rawurlencode($today),
    ];
    foreach($urls as $url){
        $raw=hpf_http($url); if($raw==='')continue;
        $j=json_decode($raw,true); if(!is_array($j)||!isset($j['events'])||!is_array($j['events']))continue;
        $result['status']='ok';$result['source']='tribe-api';
        foreach($j['events'] as $e){
            if(!is_array($e))continue;
            $startDate=(string)($e['start_date']??$e['start_date_details']['year']??'');
            $endDate=(string)($e['end_date']??$startDate);
            if($startDate===''||strtotime($endDate)===false||strtotime($endDate)<strtotime($today.' 00:00:00'))continue;
            $link=(string)($e['url']??'');
            if(!str_starts_with($link,'https://hpf.gr/'))continue;
            $result['events'][]=['title'=>hpf_text((string)($e['title']??'')),'start'=>$startDate,'end'=>$endDate,'url'=>$link,'venue'=>hpf_text((string)($e['venue']['venue']??''))];
        }
        break;
    }
    // Some TEC installations disable their REST API while leaving the public calendar accessible.
    if($result['status']!=='ok'){
        $html=hpf_http('https://hpf.gr/events/list/?tribe-bar-date='.$today);
        if($html!=='' && class_exists('DOMDocument')){
            $dom=new DOMDocument(); $prior=libxml_use_internal_errors(true);
            $loaded=$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
            libxml_clear_errors();libxml_use_internal_errors($prior);
            if($loaded){
                $xp=new DOMXPath($dom);
                $blocks=$xp->query("//*[contains(concat(' ',normalize-space(@class),' '),' tribe-events-calendar-list__event ')]");
                if($blocks && $blocks->length){
                    $result['status']='ok';$result['source']='public-calendar';
                    foreach($blocks as $block){
                        $links=$xp->query(".//a[contains(@href,'/event/') and @href]",$block);
                        if(!$links||!$links->length)continue;
                        $link=$links->item(0);$href=trim($link->getAttribute('href'));
                        if(!str_starts_with($href,'https://hpf.gr/event/'))continue;
                        $times=$xp->query('.//time[@datetime]',$block);
                        $date=$times&&$times->length?$times->item(0)->getAttribute('datetime'):'';
                        if($date===''||strtotime($date)===false)continue;
                        $title=hpf_text($link->textContent);
                        if($title==='')continue;
                        $result['events'][]=['title'=>$title,'start'=>$date,'end'=>$date,'url'=>$href,'venue'=>''];
                    }
                } elseif(str_contains($html,'tribe-events-calendar-list__no-events')){
                    $result['status']='ok';$result['source']='public-calendar';
                }
            }
        }
    }
    $unique=[];
    foreach($result['events'] as $event){$unique[$event['url']]=$event;}
    $result['events']=array_values($unique);
    usort($result['events'],static fn($a,$b)=>strcmp($a['start'],$b['start']));
    $result['events']=array_slice($result['events'],0,12);
    if($result['status']==='ok') @file_put_contents($cache,json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),LOCK_EX);
    return $result;
}
/** Map tenants to an official HPF team page; no fuzzy matching or inferred slugs. */
function hpf_resolve_team_url(array $tenant): string {
    $slug=strtolower(trim((string)($tenant['slug']??'')));
    // Additional mappings may be supplied privately without changing the shared engine.
    $map=['atlas'=>'https://hpf.gr/team/α-σ-ε-ατλας/'];
    $private=dirname(__DIR__,3).'/hpf_private/club-engine/team-map.php';
    if(is_file($private)) {
        $extra=require $private;
        if(is_array($extra)) foreach($extra as $k=>$v) if(is_string($v)) $map[strtolower((string)$k)]=$v;
    }
    $url=(string)($map[$slug]??'');
    if($url==='')return '';
    $u=parse_url($url);
    return (($u['scheme']??'')==='https' && strtolower($u['host']??'')==='hpf.gr' && str_starts_with($u['path']??'','/team/'))?$url:'';
}
function hpf_team_matches(string $teamUrl): array {
    return hpf_cache_get('official-team-v2-'.$teamUrl,900,function()use($teamUrl){
        $out=['url'=>$teamUrl,'upcoming'=>[],'finished'=>[],'mapped'=>true];
        $html=hpf_http($teamUrl);
        if($html==='')return $out;
        // Only parse verified Sports Leagues score rows, not arbitrary numbers in HTML.
        // The official team link is always available as the authoritative fallback.
        if(!class_exists('DOMDocument'))return $out;
        $dom=new DOMDocument();@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xp=new DOMXPath($dom);
        $nodes=$xp->query("//*[contains(concat(' ',normalize-space(@class),' '),' anwp-fl-game__match ')]");
        if(!$nodes)return $out;
        foreach($nodes as $node){
            $text=hpf_text($dom->saveHTML($node));
            if(mb_strlen($text,'UTF-8')>280 || mb_strlen($text,'UTF-8')<18)continue;
            if(!preg_match('/ΔΙΑΣΥΛΛΟΓΙΚΟ/u',$text))continue;
            $item=['text'=>$text,'date'=>''];
            // Do not classify as finished without a trustworthy score structure.
            $scores=$xp->query(".//*[contains(@class,'score')]",$node);
            if($scores && $scores->length>=2){
                $v=[];foreach($scores as $score){$n=trim($score->textContent);if(preg_match('/^\d{1,2}$/',$n))$v[]=$n;}
                if(count($v)>=2){$out['finished'][]=$item;continue;}
            }
            $out['upcoming'][]=$item;
        }
        $out['upcoming']=array_slice($out['upcoming'],0,2);
        $out['finished']=array_slice($out['finished'],0,3);
        return $out;
    });
}

function hpf_find_club_group(array $standing, string $clubName): array {
    $needle=hpf_norm($clubName);
    if($needle==='') return ['group'=>'','rows'=>[]];
    foreach(($standing['groups']??[]) as $group=>$rows){
        foreach($rows as $row){
            $team=hpf_norm((string)($row[1]??''));
            if($team!=='' && (str_contains($team,$needle)||str_contains($needle,$team))){
                return ['group'=>(string)$group,'rows'=>$rows];
            }
        }
    }
    return ['group'=>'','rows'=>[]];
}

/** Read all four official tables, independently of the tenant's sport or team mapping.
 * Never substitute fabricated results. Cached success 10 minutes; failed fetches 60 seconds.
 */
function hpf_interclub_standing(string $teamUrl = ''): array {
    return hpf_cache_get('interclub-4groups-v20342', 600, static function () use ($teamUrl): array {
        $out=['url'=>'https://hpf.gr/interclub/','season'=>'','groups'=>[], 'status'=>'unavailable', 'mapped'=>$teamUrl!==''];
        $html=hpf_http($out['url']);
        if ($html==='' || !class_exists('DOMDocument')) return $out;
        $dom=new DOMDocument(); $previous=libxml_use_internal_errors(true);
        $loaded=$dom->loadHTML('<?xml encoding="UTF-8"?>'.$html);
        libxml_clear_errors(); libxml_use_internal_errors($previous);
        if (!$loaded) return $out;
        $xp=new DOMXPath($dom);
        $headings=$xp->query('//h2|//h3|//h4|//h5');
        if (!$headings) return $out;
        $wanted=['Ν1','Ν2','Β1','Β2'];
        $groups=[];
        $season='';
        foreach ($headings as $heading) {
            $label=trim(preg_replace('/\s+/u',' ',(string)$heading->textContent));
            if (preg_match('/\b(20\d{2})\s*[-–]\s*(20\d{2})\b/u',$label,$sm)) {
                // The first season with a complete set of tables is the most recent published one.
                if (count($groups)===4) break;
                if ($groups) { $groups=[]; }
                $season=$sm[1].'-'.$sm[2];
            }
            $group=mb_strtoupper($label,'UTF-8');
            if (!in_array($group,$wanted,true) || isset($groups[$group])) continue;
            // Table must belong to this heading; stop before the next group/season heading.
            $node=$heading;
            $table=null;
            for($step=0;$step<65;$step++) {
                $node=$xp->query('following::*[self::table or self::h2 or self::h3 or self::h4 or self::h5][1]',$node)->item(0);
                if (!$node) break;
                if (strtolower($node->nodeName)==='table') { $table=$node; break; }
                $nextLabel=trim(preg_replace('/\s+/u',' ',(string)$node->textContent));
                if (in_array(mb_strtoupper($nextLabel,'UTF-8'),$wanted,true) || preg_match('/20\d{2}\s*[-–]\s*20\d{2}/',$nextLabel)) break;
            }
            if (!$table) continue;
            $rows=[];
            $trNodes=$xp->query('.//tr',$table);
            foreach($trNodes?:[] as $tr) {
                $cells=[];
                foreach($xp->query('./th|./td',$tr) as $td) $cells[]=trim(preg_replace('/\s+/u',' ',(string)$td->textContent));
                if(count($cells)<9) continue;
                // Official standings columns: #, Team, PL, W, L, sf, sa, sd, pts.
                $cells=array_slice($cells,0,9);
                if(!preg_match('/^\d{1,3}$/',$cells[0])) continue;
                $cells[1]=hpf_clean_team_name($cells[1]);
                if($cells[1]==='' || !preg_match('/^\d+$/',$cells[2])) continue;
                $rows[]=$cells;
            }
            if ($rows) $groups[$group]=$rows;
            if(count($groups)===4) break;
        }
        $out['groups']=$groups;
        $out['season']=$season;
        $out['status']=count($groups)===4?'ok':($groups?'partial':'unavailable');
        return $out;
    });
}
function hpf_date_el(string $v): string { $ts=strtotime($v); return $ts?date('d.m.Y',$ts):$v; }
