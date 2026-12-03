<?php

require_once __DIR__ . '/MobileAccount.php';

/**
 * Administration des comptes utilisateurs (recherche, consultation, actions).
 * Utilise des requêtes préparées sur la connexion mysqli existante et respecte
 * la hiérarchie des rôles ainsi que les invariants de MobileAccount / AccountSecurity.
 */
class AdminUserService
{
    private $db;
    private $accounts;
    private $forumChecker;
    private $forumCreator;
    private $deleteUser;
    private $sendMail;
    private $clock;

    public static function levelLabel($level)
    {
        $labels = array(
            0 => 'Administrateur',
            1 => 'Modérateur',
            2 => 'Membre',
            5 => 'Visiteur',
            98 => 'En attente',
            99 => 'Désactivé',
        );
        return $labels[intval($level)] ?? ('Niveau ' . intval($level));
    }

    public static function authTypeLabel($user)
    {
        if (!empty($user->password_v2)) {
            return 'Mot de passe sécurisé (bcrypt)';
        }
        if (($user->password ?? '') === 'federated') {
            return 'Google / Apple uniquement';
        }
        if (preg_match('/^[a-f0-9]{32}$/i', (string) ($user->password ?? ''))) {
            return 'Ancien mot de passe (MD5, migré à la prochaine connexion)';
        }
        return 'Aucun mot de passe';
    }

    public function __construct($db = null, $accounts = null, $hooks = array())
    {
        $this->db = $db ?: Bdo_Cfg::getVar('connexion');
        $this->accounts = $accounts ?: new MobileAccount($this->db);
        $this->clock = $hooks['clock'] ?? function () { return time(); };
        $this->sendMail = $hooks['sendMail'] ?? function ($email, $subject, $body) {
            require_once dirname(__DIR__, 2) . '/inc/mail.php';
            return bdovoreMail($email, $subject, $body);
        };
        $this->forumChecker = $hooks['hasForum'] ?? function ($username) {
            try {
                return (bool) (new User())->hasForumAccount($username);
            } catch (Throwable $e) {
                error_log('[admin-user] forum_check_unavailable');
                return null;
            }
        };
        $this->forumCreator = $hooks['createForum'] ?? function ($username, $email) {
            ob_start();
            try {
                (new User())->setForumAccount($username, bin2hex(random_bytes(24)), $email);
                return true;
            } catch (Throwable $e) {
                error_log('[admin-user] forum_create_unavailable');
                return false;
            } finally {
                ob_end_clean();
            }
        };
        $this->deleteUser = $hooks['deleteUser'] ?? function ($userId) {
            User::deleteAllDataForUser($userId);
        };
    }

    private function now()
    {
        return call_user_func($this->clock);
    }

    private function date($time = null)
    {
        return date('Y-m-d H:i:s', $time === null ? $this->now() : $time);
    }

    private function execute($sql, $params = array())
    {
        $statement = $this->db->prepare($sql);
        if ($params) {
            $statement->bind_param(str_repeat('s', count($params)), ...$params);
        }
        $statement->execute();
        return $statement;
    }

    private function row($sql, $params = array())
    {
        $statement = $this->execute($sql, $params);
        $row = $statement->get_result()->fetch_object();
        $statement->close();
        return $row;
    }

    private function change($sql, $params = array())
    {
        $statement = $this->execute($sql, $params);
        $affected = $statement->affected_rows;
        $statement->close();
        return $affected;
    }

    private function hasTable($tableName)
    {
        $row = $this->row(
            'SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            array($tableName)
        );
        return $row && intval($row->total) === 1;
    }

    public function canManage($actor, $target)
    {
        if (!$actor || !$target) return false;
        if (intval($actor->level) > 1) return false;
        if (intval($actor->user_id) === intval($target->user_id)) return false;
        return intval($target->level) > intval($actor->level);
    }

    public function canChangeRole($actor, $target)
    {
        return $this->canManage($actor, $target)
            && intval($actor->level) === 0
            && in_array(intval($target->level), array(1, 2), true);
    }

    public function canDelete($actor, $target)
    {
        return $this->canManage($actor, $target) && intval($target->level) >= 2;
    }

    private function assertManageable($actor, $targetId)
    {
        $target = $this->accounts->user(intval($targetId));
        if (!$target) {
            throw new MobileAccountException('Utilisateur introuvable.', 404, 'user_not_found');
        }
        if (!$this->canManage($actor, $target)) {
            throw new MobileAccountException('Vous n’avez pas les droits nécessaires pour modifier ce compte.', 403, 'forbidden');
        }
        return $target;
    }

    public function statusCounts()
    {
        $counts = array('all' => 0, 'pending' => 0, 'disabled' => 0, 'staff' => 0);
        $statement = $this->execute('SELECT level, COUNT(*) AS total FROM users GROUP BY level');
        $result = $statement->get_result();
        while ($row = $result->fetch_object()) {
            $n = intval($row->total);
            $lvl = intval($row->level);
            $counts['all'] += $n;
            if ($lvl === 98) $counts['pending'] += $n;
            elseif ($lvl === 99) $counts['disabled'] += $n;
            elseif ($lvl <= 1) $counts['staff'] += $n;
        }
        $statement->close();
        return $counts;
    }

    public function search($query = '', $status = 'all', $limit = 50)
    {
        $query = is_string($query) ? trim($query) : '';
        $status = in_array($status, array('all', 'pending', 'disabled', 'staff'), true) ? $status : 'all';
        $limit = max(1, min(100, intval($limit)));

        $where = array();
        $params = array();

        if ($status === 'pending') {
            $where[] = 'u.level = 98';
        } elseif ($status === 'disabled') {
            $where[] = 'u.level = 99';
        } elseif ($status === 'staff') {
            $where[] = 'u.level <= 1';
        }

        if ($query !== '') {
            $like = '%' . $query . '%';
            if (ctype_digit($query)) {
                $where[] = '(u.user_id = ? OR u.username LIKE ? OR u.email LIKE ?)';
                $params[] = $query;
                $params[] = $like;
                $params[] = $like;
            } else {
                $where[] = '(u.username LIKE ? OR u.email LIKE ?)';
                $params[] = $like;
                $params[] = $like;
            }
        }

        $albumCountSql = $this->hasTable('users_album')
            ? '(SELECT COUNT(*) FROM users_album ua WHERE ua.user_id = u.user_id)'
            : '0';

        $sql = 'SELECT u.user_id, u.username, u.email, u.level, u.email_verified_at, u.email_verified_address,
                u.last_connect, u.nb_connect, ' . $albumCountSql . ' AS album_count
                FROM users u'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ($query !== '' ? ' ORDER BY u.username ASC' : ' ORDER BY u.user_id DESC')
            . ' LIMIT ' . $limit;

        $statement = $this->execute($sql, $params);
        $result = $statement->get_result();
        $rows = array();
        while ($row = $result->fetch_object()) {
            $row->email_verified = AccountSecurity::emailVerified($row);
            $row->level_label = self::levelLabel($row->level);
            $row->album_count = intval($row->album_count);
            $rows[] = $row;
        }
        $statement->close();
        return $rows;
    }

    public function getDetail($userId)
    {
        $user = $this->accounts->user(intval($userId));
        if (!$user) return null;

        $albumCount = 0;
        if ($this->hasTable('users_album')) {
            $row = $this->row('SELECT COUNT(*) AS total FROM users_album WHERE user_id = ?', array($user->user_id));
            $albumCount = $row ? intval($row->total) : 0;
        }

        $pendingChallenge = null;
        if (intval($user->level) === 98 && $this->hasTable('mobile_challenges')) {
            $pendingChallenge = $this->row(
                "SELECT id, created_at, expires_at, attempts FROM mobile_challenges WHERE user_id = ? AND purpose = 'register' AND consumed_at IS NULL ORDER BY created_at DESC LIMIT 1",
                array($user->user_id)
            );
        }

        $user->email_verified = AccountSecurity::emailVerified($user);
        $user->level_label = self::levelLabel($user->level);
        $user->auth_type_label = self::authTypeLabel($user);
        $user->album_count = $albumCount;
        $user->has_forum_account = call_user_func($this->forumChecker, $user->username);
        $user->pending_challenge = $pendingChallenge;
        return $user;
    }

    private function revokeAccess($userId)
    {
        $now = $this->date();
        $this->change('UPDATE users SET API_TOKEN = NULL, DATE_TOKEN = NULL, LAST_UPDATE = LAST_UPDATE WHERE user_id = ?', array($userId));
        if ($this->hasTable('mobile_challenges')) {
            $this->change('UPDATE mobile_challenges SET consumed_at = ? WHERE user_id = ? AND consumed_at IS NULL', array($now, $userId));
        }
        if ($this->hasTable('password_reset_tokens')) {
            $this->change('DELETE FROM password_reset_tokens WHERE user_id = ?', array($userId));
        }
        if ($this->hasTable('mobile_sessions')) {
            $this->change('UPDATE mobile_sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', array($now, $userId));
        }
    }

    public function activatePending($actor, $targetId)
    {
        $target = $this->assertManageable($actor, $targetId);
        if (intval($target->level) !== 98) {
            throw new MobileAccountException('Ce compte n’est pas en attente de validation.');
        }
        $now = $this->date();
        $this->change(
            'UPDATE users SET level = 2, email_verified_address = email, email_verified_at = ?, LAST_UPDATE = LAST_UPDATE WHERE user_id = ? AND level = 98',
            array($now, $target->user_id)
        );
        if ($this->hasTable('mobile_challenges')) {
            $this->change(
                "UPDATE mobile_challenges SET consumed_at = ? WHERE user_id = ? AND purpose = 'register' AND consumed_at IS NULL",
                array($now, $target->user_id)
            );
        }
        call_user_func($this->forumCreator, $target->username, $target->email);
        return $this->accounts->user($target->user_id);
    }

    public function resendValidationCode($actor, $targetId)
    {
        $target = $this->assertManageable($actor, $targetId);
        return $this->accounts->resendRegistrationCode($target);
    }

    public function verifyEmail($actor, $targetId)
    {
        $target = $this->assertManageable($actor, $targetId);
        if (intval($target->level) >= 98) {
            throw new MobileAccountException('Activez d’abord ce compte avant de vérifier son adresse e-mail.');
        }
        if (!filter_var(trim((string) $target->email), FILTER_VALIDATE_EMAIL)) {
            throw new MobileAccountException('L’adresse e-mail enregistrée sur ce compte est invalide.');
        }
        $this->change(
            'UPDATE users SET email_verified_address = email, email_verified_at = ?, LAST_UPDATE = LAST_UPDATE WHERE user_id = ? AND level < 98',
            array($this->date(), $target->user_id)
        );
        return $this->accounts->user($target->user_id);
    }

    public function disableAccount($actor, $targetId)
    {
        $target = $this->assertManageable($actor, $targetId);
        if (intval($target->level) === 99) {
            throw new MobileAccountException('Ce compte est déjà désactivé.');
        }
        $this->change(
            'UPDATE users SET level = 99, LAST_UPDATE = LAST_UPDATE WHERE user_id = ?',
            array($target->user_id)
        );
        $this->revokeAccess($target->user_id);
        return $this->accounts->user($target->user_id);
    }

    public function reactivateAccount($actor, $targetId)
    {
        $target = $this->assertManageable($actor, $targetId);
        if (intval($target->level) !== 99) {
            throw new MobileAccountException('Ce compte n’est pas désactivé.');
        }
        $this->change(
            'UPDATE users SET level = 2, LAST_UPDATE = LAST_UPDATE WHERE user_id = ? AND level = 99',
            array($target->user_id)
        );
        return $this->accounts->user($target->user_id);
    }

    public function setRole($actor, $targetId, $newLevel)
    {
        $target = $this->assertManageable($actor, $targetId);
        $newLevel = intval($newLevel);
        if (!$this->canChangeRole($actor, $target) || !in_array($newLevel, array(1, 2), true)) {
            throw new MobileAccountException('Seul un administrateur peut modifier le rôle entre Membre et Modérateur.', 403, 'forbidden');
        }
        $this->change(
            'UPDATE users SET level = ?, LAST_UPDATE = LAST_UPDATE WHERE user_id = ? AND level IN (1, 2)',
            array($newLevel, $target->user_id)
        );
        return $this->accounts->user($target->user_id);
    }

    public function updatePreferences($actor, $targetId, $input)
    {
        $target = $this->assertManageable($actor, $targetId);
        return $this->accounts->updateProfile($target, $input);
    }

    public function createForumAccount($actor, $targetId)
    {
        $target = $this->assertManageable($actor, $targetId);
        if (intval($target->level) >= 98) {
            throw new MobileAccountException('Le compte doit être actif pour créer un compte forum.');
        }
        $ok = call_user_func($this->forumCreator, $target->username, $target->email);
        if (!$ok) {
            throw new MobileAccountException('Impossible de créer le compte forum pour le moment.', 503, 'forum_unavailable');
        }
        return true;
    }

    public function deleteAccount($actor, $targetId, $actorPassword)
    {
        $target = $this->assertManageable($actor, $targetId);
        if (!$this->canDelete($actor, $target)) {
            throw new MobileAccountException('Impossible de supprimer un compte administrateur ou modérateur. Modifiez d’abord son rôle.', 403, 'protected_account');
        }
        $freshActor = $this->accounts->user($actor->user_id);
        if (!$freshActor || !AccountSecurity::verifyPassword($actorPassword, $freshActor)) {
            throw new MobileAccountException('Votre mot de passe administrateur est invalide.', 401, 'invalid_credentials');
        }
        $wasActive = intval($target->level) < 98;
        $email = $target->email;
        $username = $target->username;

        call_user_func($this->deleteUser, intval($target->user_id));

        if ($wasActive && filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL)) {
            $body = "Bonjour " . $username . ",\n\n"
                . "Votre compte BDovore a été supprimé par l'équipe d'administration.\n\n"
                . "L'équipe BDovore";
            try {
                call_user_func($this->sendMail, $email, 'BDOVORE - suppression de votre compte', $body);
            } catch (Throwable $e) {
                error_log('[admin-user] delete_mail_unavailable');
            }
        }
        return array('user_id' => intval($target->user_id), 'username' => $username);
    }
}
