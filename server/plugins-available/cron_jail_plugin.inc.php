<?php

/*
Copyright (c) 2026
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


/*
 * FreeBSD: chrooted cron jobs run in the chroot environment of the website
 * (server/lib/classes/jail.inc.php), the counterpart of cron_jailkit_plugin.
 * cron_plugin writes them into the host's cron.d with chroot(8) (jail::cron_command()).
 *
 * The plugin also takes care of the environment when the website changes. It is loaded
 * before cron_plugin (plugins are loaded by name), so the environment exists before the
 * cron file is written. Its website handlers are registered first, before those
 * of the web server plugins (apache2_plugin loads earlier by name): the environment is
 * unmounted before a website is deleted or its document root is moved.
 */

class cron_jail_plugin {

	var $plugin_name = 'cron_jail_plugin';
	var $class_name = 'cron_jail_plugin';

	private $restart_after_run = array();

	function onInstall() {
		global $conf;
		return PHP_OS_FAMILY == 'BSD' && php_uname('s') == 'FreeBSD' && $conf['services']['web'] == true;
	}

	function onLoad() {
		global $app;
		$app->plugins->registerEvent('cron_insert', $this->plugin_name, 'cron');
		$app->plugins->registerEvent('cron_update', $this->plugin_name, 'cron');
		$app->plugins->registerEvent('cron_delete', $this->plugin_name, 'cron_delete');
		$app->plugins->registerEvent('web_domain_update', $this->plugin_name, 'web_domain_update', true);
		$app->plugins->registerEvent('web_domain_delete', $this->plugin_name, 'web_domain_delete', true);
	}

	//* insert and update of a cron job
	function cron($event_name, $data) {
		global $app;
		$app->uses('system,jail');
		$new = $data['new'];
		if($new['type'] == 'chrooted' && $new['active'] == 'y') {
			$web = $app->jail->web($new['parent_domain_id']);
			if(is_array($web) && $web['type'] == 'vhost') $app->jail->ensure($web);
		}
		if(isset($data['old']['type']) && $data['old']['type'] == 'chrooted') {
			$app->jail->remove_if_unused($app->jail->web($data['old']['parent_domain_id']));
		}
	}

	function cron_delete($event_name, $data) {
		global $app;
		if($data['old']['type'] != 'chrooted') return;
		$app->uses('system,jail');
		$app->jail->remove_if_unused($app->jail->web($data['old']['parent_domain_id']));
	}

	/*
	 * The environment is unmounted before the web server plugin moves or renames the website
	 * and is created again with the new path after all changes of this run.
	 */
	function web_domain_update($event_name, $data) {
		global $app;
		$app->uses('system,jail');
		$id = $data['new']['domain_id'];
		if(!$app->jail->exists($id)) return;
		if($data['new']['document_root'] == $data['old']['document_root'] && $data['new']['domain'] == $data['old']['domain']
			&& $data['new']['system_user'] == $data['old']['system_user'] && $data['new']['system_group'] == $data['old']['system_group']) return;

		$app->jail->unmount($id, $data['old']['document_root']);
		if(empty($this->restart_after_run)) register_shutdown_function(array($this, 'recreate_changed'));
		$this->restart_after_run[$id] = $data['old']['document_root'];
	}

	function recreate_changed() {
		global $app;
		foreach($this->restart_after_run as $id => $old_root) {
			$web = $app->jail->web($id);
			if(!is_array($web)) continue;
			$app->jail->move_ssh_links($old_root, $web['document_root']);
			if($app->jail->in_use($id)) $app->jail->create($web);
		}
		$this->restart_after_run = array();
	}

	//* the record is gone already, the old values are enough
	function web_domain_delete($event_name, $data) {
		global $app;
		$app->uses('system,jail');
		if($app->jail->exists($data['old']['domain_id'])) $app->jail->destroy($data['old']);
	}
}
