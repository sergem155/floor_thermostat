<?php
// Heating periods, stored in this user's crontab. Each period is two
// consecutive lines with the same days: one sets the temperature at its start,
// the next one lowers it at its end. Lines that don't look like that are never
// shown, and never changed either.

const SETTEMP = '/var/www/thermostat/scripts/settemp.sh';

function fail($code, $message){
	http_response_code($code);
	header('Content-Type: application/json');
	echo json_encode(['error'=>$message]);
	exit;
}

function read_crontab(){
	exec('crontab -l 2>/dev/null',$lines); // no crontab yet = no lines
	return $lines;
}

function write_crontab($lines){
	$pipe = popen('crontab -','w');
	fwrite($pipe, $lines ? implode("\n",$lines)."\n" : '');
	if(pclose($pipe) !== 0) fail(500,'crontab was not accepted');
}

// one "minute hour * * days settemp.sh temp" line, or null
function parse_line($line){
	if(!preg_match('~^\s*(\d+)\s+(\d+)\s+\*\s+\*\s+(\*|[0-6](?:,[0-6])*)\s+'.preg_quote(SETTEMP,'~').'\s+(\d+)\s*$~',$line,$m))
		return null;
	$days = $m[3]=='*' ? range(0,6) : array_unique(array_map('intval',explode(',',$m[3])));
	sort($days);
	return ['minute'=>intval($m[1]),'hour'=>intval($m[2]),'days'=>$days,'temp'=>intval($m[4])];
}

// periods, each with the index of its first crontab line in 'line'
function find_periods($lines){
	$periods = array();
	for($i=0; $i+1<count($lines); $i++){
		$on = parse_line($lines[$i]);
		$off = parse_line($lines[$i+1]);
		if(!$on || !$off || $on['days']!=$off['days'] || $on['temp']<=$off['temp']
			|| $on['hour']*60+$on['minute'] >= $off['hour']*60+$off['minute']) continue;
		$days_key = count($on['days'])==7 ? '*' : implode(',',$on['days']);
		$periods[] = [
			'minute1'=>$on['minute'],
			'hour1'=>$on['hour'],
			'temp1'=>$on['temp'],
			'minute2'=>$off['minute'],
			'hour2'=>$off['hour'],
			'temp2'=>$off['temp'],
			'days'=>array_map('strval',$on['days']), // the UI compares strings
			'scheduleId'=>sprintf('%s-%02d:%02d-%02d:%02d',$days_key,
				$on['hour'],$on['minute'],$off['hour'],$off['minute']),
			'line'=>$i
		];
		$i++; // the second line is taken
	}
	return $periods;
}

// removes the period with this id, returns whether there was one
function remove_period(&$lines, $id){
	foreach(find_periods($lines) as $p){
		if($p['scheduleId']===$id){
			array_splice($lines,$p['line'],2);
			return true;
		}
	}
	return false;
}

function int_field($data, $key, $min, $max){
	$v = isset($data[$key]) ? filter_var($data[$key],FILTER_VALIDATE_INT) : false;
	if($v===false || $v<$min || $v>$max) fail(400,"bad $key");
	return $v;
}

$item = isset($_GET['item']) ? $_GET['item'] : '';
if($item=='list') $item = '';

if($_SERVER['REQUEST_METHOD']=='GET'){
	$periods = find_periods(read_crontab());
	usort($periods,function($a,$b){ // by days, then by time
		return strcmp($a['scheduleId'],$b['scheduleId']);
	});
	foreach($periods as &$p) unset($p['line']);
	unset($p);
	if($item){ // getting specific item
		$found = array_filter($periods,function($p) use($item){ return $p['scheduleId']===$item; });
		$periods = $found ? reset($found) : array();
	}
	header('Content-Type: application/json');
	echo json_encode($periods);
}elseif($_SERVER['REQUEST_METHOD']=='POST'){ // add, or replace the one with the same scheduleId
	$data = json_decode(file_get_contents('php://input'),true);
	if(!is_array($data)) fail(400,'bad request');
	$minute1 = int_field($data,'minute1',0,59);
	$hour1 = int_field($data,'hour1',0,23);
	$temp1 = int_field($data,'temp1',41,90);
	$minute2 = int_field($data,'minute2',0,59);
	$hour2 = int_field($data,'hour2',0,23);
	$temp2 = int_field($data,'temp2',41,90);
	$days = array();
	foreach(isset($data['days']) && is_array($data['days']) ? $data['days'] : array() as $day)
		$days[] = int_field(['day'=>$day],'day',0,6);
	$days = array_unique($days);
	sort($days);
	if(!$days) fail(400,'no days');
	if($hour1*60+$minute1 >= $hour2*60+$minute2) fail(400,'must end later than it starts');
	if($temp1 <= $temp2) fail(400,'must be warmer than the temperature after it');

	$lines = read_crontab();
	if(isset($data['scheduleId'])) remove_period($lines,$data['scheduleId']);
	$when = '* * '.implode(',',$days).' '.SETTEMP;
	$lines[] = "$minute1 $hour1 $when $temp1";
	$lines[] = "$minute2 $hour2 $when $temp2";
	write_crontab($lines);
}elseif($_SERVER['REQUEST_METHOD']=='DELETE'){
	if(!$item) fail(400,'no item');
	$lines = read_crontab();
	if(remove_period($lines,$item)) write_crontab($lines);
}
