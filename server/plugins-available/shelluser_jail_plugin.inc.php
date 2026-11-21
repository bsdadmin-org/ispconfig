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
 * FreeBSD: jailed shell users (chroot "jailkit") log in to the host's sshd on port 22,
 * which chroots them to the chroot environment of the website
 * (server/lib/classes/jail.inc.php); the counterpart of shelluser_jailkit_plugin.
 * shelluser_base_plugin (loaded before this plugin) creates the home directory and
 * the account on the host (group ispcjail); this plugin gives the account its shell,
 * password and home in the environment.
 */

class shelluser_jail_plugin {

	var $plugin_name = 'shelluser_jail_plugin';
	var $class_name = 'shelluser_jail_plugin';

	function onInstall() {
		global $conf;
		return PHP_OS_FAMILY == 'BSD' && php_uname('s') == 'FreeBSD' && $conf['services']['web'] == true;
	}

	function onLoad() {
		global $app;
		$app->plugins->registerEvent('shell_user_insert', $this->plugin_name, 'shell_user');
		$app->plugins->registerEvent('shell_user_update', $this->plugin_name, 'shell_user');
		$app->plugins->registerEvent('shell_user_delete', $this->plugin_name, 'shell_user_delete');
	}

	//* insert and update of a shell user
	function shell_user($event_name, $data) {
		global $app;
		$app->uses('system,jail');

		$new = $data['new'];
		$old = isset($data['old']) ? $data['old'] : array();

		//* a user that was jailed and is not anymore (or was renamed or deactivated) leaves the environment
		if(!empty($old['username']) && $old['chroot'] == 'jailkit' && ($new['chroot'] != 'jailkit' || $new['username'] != $old['username'] || $new['active'] != 'y' || $new['parent_domain_id'] != $old['parent_domain_id'])) {
			$old_web = $app->jail->web($old['parent_domain_id']);
			if(is_array($old_web)) {
				$app->jail->delete_user($old_web, $old['username']);
				$app->jail->remove_if_unused($old_web);
			}
		}

		if($new['chroot'] != 'jailkit' || $new['active'] != 'y') return;

		$web = $app->jail->web($new['parent_domain_id']);
		if(!is_array($web) || $web['type'] != 'vhost' || $new['puser'] != $web['system_user']) {
			$app->log('Jailed shell user '.$new['username'].' skipped: the website does not exist on this server or the user does not belong to it.', LOGLEVEL_WARN);
			return;
		}
		if(!$app->jail->ensure($web)) return;

		if(!$app->jail->set_user($web, $new['username'], $new['shell'], $new['password'])) return;
		$this->write_keys($web, $new);
		$app->log('Jailed shell user '.$new['username'].' chrooted to '.$web['document_root'], LOGLEVEL_DEBUG);
	}

	function shell_user_delete($event_name, $data) {
		global $app;
		$old = $data['old'];
		if($old['chroot'] != 'jailkit') return;
		$app->uses('system,jail');
		$web = $app->jail->web($old['parent_domain_id']);
		if(is_array($web)) {
			$app->jail->delete_user($web, $old['username']);
			$app->jail->remove_if_unused($web);
		}
		//* shelluser_base_plugin leaves the host account of a jailed user to the jail plugin (like to the jailkit plugin)
		if($app->system->is_user($old['username']) && $app->system->is_allowed_user($old['username'], true, false)) {
			$app->system->user_del($old['username'], true);
			$app->log('Deleted the host account of the jailed shell user '.$old['username'], LOGLEVEL_DEBUG);
		}
	}

	/*
	 * authorized_keys of the user (/home/<user>/.ssh in the environment = <document root>/home/<user>/.ssh,
	 * AuthorizedKeysFile of the sshd Match block):
	 * the key of the client and the key of the shell user, written as the website user
	 */
	private function write_keys($web, $user) {
		global $app;
		$home = rtrim($web['document_root'], '/').'/home/'.$user['username'];
		if(!is_dir($home) || !$app->system->checkpath($home.'/.ssh/authorized_keys')) {
			$app->log('Jailed shell user '.$user['username'].': home directory '.$home.' not found, no SSH keys written.', LOGLEVEL_WARN);
			return;
		}

		$keys = array();
		$client = $app->db->queryOneRecord("SELECT client.ssh_rsa FROM web_domain, sys_group, client WHERE web_domain.domain_id = ? AND sys_group.groupid = web_domain.sys_groupid AND client.client_id = sys_group.client_id", $web['domain_id']);
		if(is_array($client) && trim((string)$client['ssh_rsa']) != '') $keys[] = trim($client['ssh_rsa']);
		if(trim((string)$user['ssh_rsa']) != '') $keys[] = trim($user['ssh_rsa']);

		$ssh_dir = $home.'/.ssh';
		if(!is_dir($ssh_dir)) $app->system->mkdir($ssh_dir, false, 0700, false, $web['system_user']);
		$app->system->chmod($ssh_dir, 0700, false, $web['system_user']);
		$app->system->file_put_contents($ssh_dir.'/authorized_keys', implode("\n", $keys)."\n", false, $web['system_user']);
		$app->system->chmod($ssh_dir.'/authorized_keys', 0600, false, $web['system_user']);
	}
}
