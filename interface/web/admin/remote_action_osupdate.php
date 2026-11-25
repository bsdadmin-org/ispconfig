<?php
/*
Copyright (c) 2010, Till Brehm, projektfarm Gmbh and Oliver Vogel www.muv.com
All rights reserved.

Redistribution and use in source and binary forms, with or without modification,
are permitted provided that the following conditions are met:

    * Redistributions of source code must retain the above copyright notice,
      this list of conditions and the following disclaimer.
    * Redistributions in binary form must reproduce the above copyright notice,
      this list of conditions and the following disclaimer in the documentation
      and/or other materials provided with the distribution.
    * Neither the name of ISPConfig nor the names of its contributors
      may be used to endorse or promote products derived from this software without
      specific prior written permission.

THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND
ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE DISCLAIMED.
IN NO EVENT SHALL THE COPYRIGHT OWNER OR CONTRIBUTORS BE LIABLE FOR ANY DIRECT,
INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES (INCLUDING,
BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES; LOSS OF USE,
DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON ANY THEORY
OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT (INCLUDING
NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS SOFTWARE,
EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
*/

require_once '../../lib/config.inc.php';
require_once '../../lib/app.inc.php';

//* Check permissions for module
$app->auth->check_module_permissions('admin');
$app->auth->check_security_permissions('admin_allow_osupdate');

//* This is only allowed for administrators
if(!$app->auth->is_admin()) die('Allowed for administrators only.');

$app->uses('tpl');

$app->tpl->newTemplate('form.tpl.htm');
$app->tpl->setInclude('content_tpl', 'templates/remote_action_osupdate.htm');

//* load language file
$lng_file = 'lib/lang/'.$app->functions->check_language($_SESSION['s']['language']).'_remote_action.lng';
include $lng_file;

/*
 * We need a list of all Servers
 */
$sysServers = $app->db->queryAllRecords("SELECT server_id, server_name FROM server order by server_name");
$dropDown = "<option value='*'>" . $wb['select_all_server'] . "</option>";
foreach ($sysServers as $server) {
	$dropDown .= "<option value='" . $server['server_id'] . "'>" . $server['server_name'] . "</option>";
}
$app->tpl->setVar('server_option', $dropDown);

$msg = '';

/*
 * If the user wants to do the action, write this to our db
*/
if (isset($_POST['server_select'])) {
	
	//* CSRF Check
	$app->auth->csrf_token_check();
	
	$server = $_POST['server_select'];
	$servers = array();
	if ($server == '*') {
		/* We need ALL Servers */
		foreach ($sysServers as $server) {
			$servers[] = $server['server_id'];
		}
	}
	else {
		/* We need only the selected Server, it must exist */
		foreach ($sysServers as $server) {
			if ($server['server_id'] == $app->functions->intval($_POST['server_select'])) $servers[] = $app->functions->intval($server['server_id']);
		}
	}
	foreach ($servers as $serverId) {
		$sql = "INSERT INTO sys_remoteaction (server_id, tstamp, action_type, action_param, action_state, response) " .
			"VALUES (?, UNIX_TIMESTAMP(), 'os_update', '', 'pending', '')";
		$app->db->query($sql, $serverId);
	}
	if (!empty($servers)) $msg = $wb['action_scheduled'];
}

$app->tpl->setVar('msg', $msg);

/*
 * FreeBSD (the operating system the monitor reports, assumed the same on all servers):
 * its own description, and the last OS update of each server. Linux: unchanged.
 */
$is_freebsd = false;
$records = array();
foreach ($sysServers as $server) {
	$os = $app->db->queryOneRecord("SELECT data FROM monitor_data WHERE server_id = ? AND type = 'os_info' ORDER BY created DESC LIMIT 1", $server['server_id']);
	$os_data = is_array($os) ? @unserialize($os['data'], ['allowed_classes' => false]) : false;
	if (!is_array($os_data) || ($os_data['name'] ?? '') != 'FreeBSD') continue;
	$is_freebsd = true;
	$last = $app->db->queryOneRecord("SELECT tstamp, action_state, response FROM sys_remoteaction WHERE server_id = ? AND action_type = 'os_update' ORDER BY action_id DESC LIMIT 1", $server['server_id']);
	$records[] = array(
		'server_name' => $server['server_name'],
		'os' => trim($os_data['name'].' '.($os_data['version'] ?? '')),
		'time' => is_array($last) ? date('Y-m-d H:i', $last['tstamp']) : $wb['osupdate_none_txt'],
		'state' => is_array($last) ? $last['action_state'] : '',
		'response' => is_array($last) ? (string)$last['response'] : ''
	);
}
if ($is_freebsd) {
	$wb['do_osupdate_desc'] = $wb['do_osupdate_desc_freebsd'];
	$app->tpl->setVar('is_freebsd', 1);
	$app->tpl->setLoop('osupdate_records', $app->functions->htmlentities($records));
}

//* SET csrf token
$csrf_token = $app->auth->csrf_token_get('osupdate');
$app->tpl->setVar('_csrf_id',$csrf_token['csrf_id']);
$app->tpl->setVar('_csrf_key',$csrf_token['csrf_key']);

$app->tpl->setVar($wb);

$app->tpl_defaults();
$app->tpl->pparse();


?>
