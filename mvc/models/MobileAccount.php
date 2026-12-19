<?php

require_once dirname(__DIR__, 2) . '/inc/account_security.php';
require_once dirname(__DIR__, 2) . '/inc/account_login.php';

class MobileAccountException extends RuntimeException
{
    public $status;
    public $errorCode;
    public function __construct($message, $status = 422, $errorCode = 'validation_error')
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $errorCode;
    }
}

/** Dedicated account service, using the application's existing mysqli connection. */
class MobileAccount
{
    private $db;
    private $sendMail;
    private $clock;
    private $columnLengths;

    public function __construct($db = null, $sendMail = null, $clock = null)
    {
        $this->db = $db ?: Bdo_Cfg::getVar('connexion');
        $this->sendMail = $sendMail ?: function ($email, $subject, $body) {
            require_once dirname(__DIR__, 2) . '/inc/mail.php';
            return bdovoreMail($email, $subject, $body);
        };
        $this->clock = $clock ?: function () { return time(); };
    }

    private function now() { return call_user_func($this->clock); }
    private function date($time = null) { return date('Y-m-d H:i:s', $time === null ? $this->now() : $time); }
    private function execute($sql, $params = array())
    {
        $statement = $this->db->prepare($sql);
        if ($params) $statement->bind_param(str_repeat('s', count($params)), ...$params);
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
    public function user($id) { return $this->row('SELECT * FROM users WHERE user_id = ?', array($id)); }
    public function findUser($username) { return $this->row('SELECT * FROM users WHERE username = ?', array($username)); }
    private function denied()
    {
        throw new MobileAccountException('Identifiant ou mot de passe invalide.', 401, 'invalid_credentials');
    }
    private function text($input, $field, $max, $required = false)
    {
        $value = $input[$field] ?? '';
        if (!is_string($value) || ($required && trim($value) === '') || mb_strlen($value, 'UTF-8') > $max || strpos($value, "\0") !== false) {
            throw new MobileAccountException('Champ invalide : ' . $field . '.');
        }
        return $value;
    }
    private function maxLength($field, $fallback)
    {
        if ($this->columnLengths === null) {
            $this->columnLengths = array();
            $result = $this->db->query('SHOW COLUMNS FROM users');
            while ($column = $result->fetch_object()) {
                if (preg_match('/^(?:var)?char\((\d+)\)/i', $column->Type, $match)) $this->columnLengths[$column->Field] = intval($match[1]);
            }
        }
        return $this->columnLengths[$field] ?? $fallback;
    }
    private function email($input)
    {
        $email = trim($this->text($input, 'email', $this->maxLength('email', 40), true));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || AccountSecurity::isReservedEmailDomain($email)) {
            throw new MobileAccountException('Adresse e-mail invalide.');
        }
        return $email;
    }
    private function newPassword($input)
    {
        $password = $this->text($input, 'password', 72, true);
        $error = AccountSecurity::passwordError($password);
        if ($error) throw new MobileAccountException($error);
        return $password;
    }

    public function throttle($action, $identity, $limit, $seconds)
    {
        $bucket = hash('sha256', $action . ':' . $identity);
        $now = $this->date();
        $expiry = $this->date($this->now() + $seconds);
        $this->change('INSERT INTO mobile_rate_limits (bucket, attempts, expires_at) VALUES (?, 1, ?)
            ON DUPLICATE KEY UPDATE attempts = IF(expires_at <= ?, 1, attempts + 1), expires_at = IF(expires_at <= ?, VALUES(expires_at), expires_at)', array($bucket, $expiry, $now, $now));
        $row = $this->row('SELECT attempts FROM mobile_rate_limits WHERE bucket = ?', array($bucket));
        if (intval($row->attempts) > $limit) throw new MobileAccountException('Trop de tentatives. Réessayez plus tard.', 429, 'rate_limited');
    }

    /** Also used by the website and the legacy token endpoint. */
    public function authenticatePassword($username, $password, $pseudo = '')
    {
        try { $id = AccountLogin::resolve($this->db, $username, $pseudo); }
        catch (AccountLoginAmbiguous $e) { AccountSecurity::dummyPasswordCheck($password); throw new MobileAccountException($e->getMessage(), 409, 'pseudo_required'); }
        $user = $id ? $this->user($id) : null;
        // Perform an expensive check even for unknown users.
        if (!$user) {
            AccountSecurity::dummyPasswordCheck($password);
            $this->denied();
        }
        $passwordOk = AccountSecurity::verifyPassword($password, $user);
        if (!$passwordOk || intval($user->level) >= 98) {
            // A failed unique-email attempt has the same prompt as an unknown/shared email.
            if ($pseudo === '' && AccountLogin::emailAttempt($username, $user)) throw new MobileAccountException(AccountLogin::PSEUDO_REQUIRED, 409, 'pseudo_required');
            if ($passwordOk && intval($user->level) === 98) {
                throw new MobileAccountException('Votre compte n’est pas encore activé. Confirmez le lien ou le code reçu par e-mail, ou utilisez « Mot de passe oublié » pour recevoir un nouveau code.', 401, 'account_pending');
            }
            $this->denied();
        }
        if (empty($user->password_v2)) {
            // Preserve the existing MD5 migration, without imposing the new-password policy.
            $hash = password_hash($password, PASSWORD_BCRYPT, array('cost' => 12));
            $this->change("UPDATE users SET password_v2 = ?, password = 'migrated', LAST_UPDATE = LAST_UPDATE WHERE user_id = ? AND COALESCE(password_v2, '') = '' AND password = ?", array($hash, $user->user_id, $user->password));
            $user = $this->user($user->user_id);
            if (!AccountSecurity::verifyPassword($password, $user)) $this->denied();
        }
        return $user;
    }

    public function login($input, $ip)
    {
        $username = trim($this->text($input, 'username', 254, true));
        $password = $this->text($input, 'password', 4096, true);
        $this->throttle('login-ip', $ip, 60, 900);
        $this->throttle('login-user', mb_strtolower($username, 'UTF-8'), 15, 900);
        $user = $this->authenticatePassword($username, $password, $this->text($input, 'pseudo', 100));
        $token = 'bdo2_' . bin2hex(random_bytes(32));
        $now = $this->date();
        $expiry = $this->date($this->now() + BDO_MOBILE_ABSOLUTE_SECONDS);
        $this->change('INSERT INTO mobile_sessions (user_id, token_hash, credential_stamp, device_name, created_at, last_used_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            array($user->user_id, hash('sha256', $token), AccountSecurity::stamp($user), $this->text($input, 'device_name', 80), $now, $now, $expiry));
        $this->change('UPDATE users SET nb_connect = nb_connect + 1, last_connect = ?, LAST_UPDATE = LAST_UPDATE WHERE user_id = ?', array($now, $user->user_id));
        return array('token' => $token, 'expires_at' => date(DATE_ATOM, strtotime($expiry)), 'user' => $this->profile($user), 'collection_timestamp' => $user->LAST_UPDATE);
    }

    public function session($token)
    {
        if (!is_string($token) || !preg_match('/^bdo2_[a-f0-9]{64}$/D', $token)) throw new MobileAccountException('Session invalide.', 401, 'invalid_session');
        return $this->sessionByHash(hash('sha256', $token));
    }
    private function sessionByHash($hash)
    {
        $session = $this->row('SELECT * FROM mobile_sessions WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > ? AND last_used_at > ?',
            array($hash, $this->date(), $this->date($this->now() - BDO_MOBILE_IDLE_SECONDS)));
        $user = $session ? $this->user($session->user_id) : null;
        if (!$user || intval($user->level) >= 98 || !hash_equals($session->credential_stamp, AccountSecurity::stamp($user))) {
            throw new MobileAccountException('Votre session a expiré. Veuillez vous reconnecter.', 401, 'invalid_session');
        }
        $this->change('UPDATE mobile_sessions SET last_used_at = ? WHERE id = ? AND revoked_at IS NULL', array($this->date(), $session->id));
        return array('session' => $session, 'user' => $user);
    }
    public function logout($session)
    {
        $this->change('UPDATE mobile_sessions SET revoked_at = ? WHERE id = ?', array($this->date(), $session->id));
    }
    /** Issue a long-lived web "remember me" token; the cookie carries only the random value. */
    public function rememberIssue($user)
    {
        $token = 'bdo2_' . bin2hex(random_bytes(32));
        $now = $this->date();
        $this->change('INSERT INTO mobile_sessions (user_id, token_hash, credential_stamp, device_name, created_at, last_used_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            array($user->user_id, hash('sha256', $token), AccountSecurity::stamp($user), 'web', $now, $now, $this->date($this->now() + BDO_MOBILE_ABSOLUTE_SECONDS)));
        return $token;
    }
    /**
     * Validate a remember-me cookie and rotate it, keeping the original absolute expiry.
     * Returns the user and the replacement token. A revoked-but-still-valid token, or a
     * credential-stamp mismatch after a password change, is treated as a possible replay
     * and revokes every access of the account.
     */
    public function rememberLogin($token)
    {
        if (!is_string($token) || !preg_match('/^bdo2_[a-f0-9]{64}$/D', $token)) throw new MobileAccountException('Session invalide.', 401, 'invalid_session');
        $session = $this->row('SELECT * FROM mobile_sessions WHERE token_hash = ?', array(hash('sha256', $token)));
        if (!$session) throw new MobileAccountException('Session invalide.', 401, 'invalid_session');
        $user = $this->user($session->user_id);
        $now = $this->date();
        $valid = $user && intval($user->level) < 98 && $session->revoked_at === null && $session->expires_at > $now
            && $session->last_used_at > $this->date($this->now() - BDO_MOBILE_IDLE_SECONDS)
            && hash_equals($session->credential_stamp, AccountSecurity::stamp($user));
        if ($valid) {
            $newToken = 'bdo2_' . bin2hex(random_bytes(32));
            $this->change('UPDATE mobile_sessions SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', array($now, $session->id));
            $this->change('INSERT INTO mobile_sessions (user_id, token_hash, credential_stamp, device_name, created_at, last_used_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                array($user->user_id, hash('sha256', $newToken), AccountSecurity::stamp($user), $session->device_name, $now, $now, $session->expires_at));
            return array('user' => $user, 'token' => $newToken);
        }
        if ($user && ($session->revoked_at !== null || !hash_equals($session->credential_stamp, AccountSecurity::stamp($user)))) {
            $this->revokeAll($user->user_id);
        }
        throw new MobileAccountException('Session invalide.', 401, 'invalid_session');
    }
    public function revokeToken($token)
    {
        if (!is_string($token) || !preg_match('/^bdo2_[a-f0-9]{64}$/D', $token)) return;
        $this->change('UPDATE mobile_sessions SET revoked_at = ? WHERE token_hash = ? AND revoked_at IS NULL', array($this->date(), hash('sha256', $token)));
    }
    /** Pose le cookie « Rester connecté » après une authentification web réussie ; n'échoue jamais la connexion. */
    public static function issueRememberCookie($user)
    {
        if (!BDO_REMEMBER_ME_ENABLED || !is_object($user) || empty($user->user_id)) return;
        try {
            $token = (new self())->rememberIssue($user);
            AccountSecurity::rememberCookie($token, time() + BDO_MOBILE_ABSOLUTE_SECONDS);
        } catch (Throwable $e) { error_log('[account] remember_issue_unavailable'); }
    }
    public function revokeAll($id)
    {
        $this->change('UPDATE mobile_sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL', array($this->date(), $id));
        $this->change('UPDATE mobile_challenges SET consumed_at = ? WHERE user_id = ? AND consumed_at IS NULL', array($this->date(), $id));
        $this->change('UPDATE users SET API_TOKEN = NULL, DATE_TOKEN = NULL, LAST_UPDATE = LAST_UPDATE WHERE user_id = ?', array($id));
        $this->change('DELETE FROM password_reset_tokens WHERE user_id = ?', array($id));
    }
    public function profile($user)
    {
        return array('user_id' => intval($user->user_id), 'public_id' => intval($user->user_id) * 1209 + 951,
            'username' => $user->username, 'email' => $user->email, 'email_verified' => AccountSecurity::emailVerified($user), 'location' => $user->location ?? '', 'birthday' => $user->birthday ?? '',
            'open_collection' => $user->OPEN_COLLEC === 'Y', 'explicit_content' => intval($user->EXPLICIT_CONTENT) === 1,
            'newsletter' => intval($user->ABT_NEWS) === 1, 'square_type' => intval($user->CARRE_TYPE));
    }
    // Profil et timestamp courant de la collection : l'app compare ce timestamp à celui de sa copie
    // locale pour voir les changements faits depuis le site sans attendre une reconnexion.
    public function me($user)
    {
        return $this->profile($user) + array('collection_timestamp' => $user->LAST_UPDATE);
    }
    public function updateProfile($user, $input)
    {
        $allowed = array('location', 'birthday', 'open_collection', 'explicit_content', 'newsletter', 'square_type');
        if (array_diff(array_keys($input), $allowed)) throw new MobileAccountException('Champ de profil non modifiable.');
        $columns = array(); $values = array();
        foreach (array('location' => $this->maxLength('location', 20), 'birthday' => 10) as $field => $max) {
            if (!array_key_exists($field, $input)) continue;
            $value = $this->text($input, $field, $max);
            if ($field === 'birthday' && $value !== '') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value || $value > date('Y-m-d', $this->now())) throw new MobileAccountException('Date de naissance invalide (AAAA-MM-JJ).');
            }
            $columns[] = "`$field` = ?"; $values[] = $value;
        }
        foreach (array('open_collection' => 'OPEN_COLLEC', 'explicit_content' => 'EXPLICIT_CONTENT', 'newsletter' => 'ABT_NEWS') as $field => $column) {
            if (!array_key_exists($field, $input)) continue;
            if (!is_bool($input[$field])) throw new MobileAccountException('Préférence invalide : ' . $field . '.');
            $columns[] = "`$column` = ?";
            $values[] = $field === 'open_collection' ? ($input[$field] ? 'Y' : 'N') : intval($input[$field]);
        }
        if (array_key_exists('square_type', $input)) {
            if (!in_array($input['square_type'], array(0, 1), true)) throw new MobileAccountException('Présentation du carré invalide.');
            $columns[] = 'CARRE_TYPE = ?'; $values[] = $input['square_type'];
        }
        if ($columns) {
            $values[] = $user->user_id;
            $this->change('UPDATE users SET ' . implode(', ', $columns) . ', LAST_UPDATE = LAST_UPDATE WHERE user_id = ?', $values);
        }
        return $this->profile($this->user($user->user_id));
    }

    private function challenge($user, $purpose, $email)
    {
        $id = bin2hex(random_bytes(16));
        $code = (string) random_int(10000000, 99999999);
        $now = $this->date();
        // Serialize even the first challenge, when there is no row to lock yet.
        $lock = hash('sha256', $this->row('SELECT DATABASE() AS name')->name . ':challenge:' . $user->user_id . ':' . $purpose);
        if (intval($this->row('SELECT GET_LOCK(?, 5) AS acquired', array($lock))->acquired) !== 1) {
            throw new MobileAccountException('Une demande est déjà en cours. Réessayez.', 503, 'challenge_busy');
        }
        try {
            $this->db->begin_transaction();
            try {
                $this->change('UPDATE mobile_challenges SET consumed_at = ? WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL', array($now, $user->user_id, $purpose));
                $this->change('INSERT INTO mobile_challenges (id, user_id, purpose, code_hash, credential_stamp, target_email, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    array($id, $user->user_id, $purpose, hash('sha256', $id . ':' . $code), AccountSecurity::stamp($user), $email, $now, $this->date($this->now() + 600)));
                $this->db->commit();
            } catch (Throwable $e) {
                $this->db->rollback();
                throw $e;
            }
        } finally {
            $this->row('SELECT RELEASE_LOCK(?)', array($lock));
        }
        $subjects = array('register' => 'Confirmez votre compte BDovore', 'reset' => 'Réinitialisation du mot de passe BDovore', 'email' => 'Confirmez votre nouvelle adresse BDovore');
        $confirmUrl = rtrim(BDO_URL, '/') . '/compte/confirmation?c=' . $id;
        if ($purpose === 'register') {
            $linkLine = "Pour confirmer votre inscription sur le site :\n" . $confirmUrl . '&code=' . $code;
        } elseif ($purpose === 'reset') {
            $linkLine = "Pour saisir votre code et choisir un nouveau mot de passe sur le site :\n" . $confirmUrl;
        } else {
            $linkLine = "Pour saisir votre code sur le site :\n" . $confirmUrl;
        }
        $body = "Votre code BDovore : $code\n\n$linkLine\n\nIl est valable 10 minutes et ne peut être utilisé qu'une fois.\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.";
        if (!call_user_func($this->sendMail, $email, $subjects[$purpose], $body)) {
            $this->change('UPDATE mobile_challenges SET consumed_at = ? WHERE id = ?', array($now, $id));
            throw new MobileAccountException("L'e-mail n'a pas pu être envoyé. Réessayez plus tard.", 503, 'mail_unavailable');
        }
        return array('challenge_id' => $id, 'message' => 'Si les informations correspondent à un compte, un code a été envoyé par e-mail.');
    }
    /** Look up an active, unconsumed challenge by its random identifier without consuming it. */
    public function pendingChallenge($id)
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) return null;
        $challenge = $this->row('SELECT id, user_id, purpose, credential_stamp, target_email, expires_at FROM mobile_challenges WHERE id = ? AND consumed_at IS NULL AND expires_at > ? AND attempts < 5',
            array($id, $this->date()));
        if (!$challenge) return null;
        $user = $this->user($challenge->user_id);
        if (!$user || !hash_equals($challenge->credential_stamp, AccountSecurity::stamp($user))) return null;
        if ($challenge->purpose === 'register' && intval($user->level) !== 98) return null;
        if ($challenge->purpose === 'reset' && intval($user->level) > 98) return null;
        if ($challenge->purpose === 'email' && intval($user->level) >= 98) return null;
        if (in_array($challenge->purpose, array('register', 'reset'), true) && strcasecmp($challenge->target_email, $user->email) !== 0) return null;
        return $challenge;
    }
    /** Look up an expired (or locked-out) registration challenge whose account is still pending. */
    public function expiredRegistrationChallenge($id)
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) return null;
        $challenge = $this->row("SELECT id, user_id, purpose, credential_stamp, target_email, expires_at FROM mobile_challenges WHERE id = ? AND purpose = 'register' AND consumed_at IS NULL",
            array($id));
        if (!$challenge) return null;
        $user = $this->user($challenge->user_id);
        if (!$user || intval($user->level) !== 98 || !hash_equals($challenge->credential_stamp, AccountSecurity::stamp($user))) return null;
        if (strcasecmp($challenge->target_email, $user->email) !== 0) return null;
        return $challenge;
    }
    /** Re-issue a registration confirmation code from an expired registration challenge link. */
    public function resendExpiredRegistration($challengeId, $ip)
    {
        $this->throttle('register-resend-ip', $ip, 10, 900);
        $challenge = $this->expiredRegistrationChallenge($challengeId);
        if (!$challenge) throw new MobileAccountException('Ce lien de confirmation n’est plus valide.', 422, 'invalid_code');
        $user = $this->user($challenge->user_id);
        $this->throttle('register-resend', $user->user_id, 1, 60);
        return $this->challenge($user, 'register', $user->email);
    }
    /** Re-issue a registration confirmation code after the user proved their password at login. */
    public function resendPendingLogin($userId, $ip)
    {
        $this->throttle('register-resend-ip', $ip, 10, 900);
        $user = $this->user(intval($userId));
        if (!$user || intval($user->level) !== 98) throw new MobileAccountException('Ce compte n’est plus en attente de validation.');
        $this->throttle('register-resend', $user->user_id, 1, 60);
        return $this->challenge($user, 'register', $user->email);
    }
    private function consume($input, $purpose, $userId = null)
    {
        $id = $this->text($input, 'challenge_id', 32, true);
        $code = $this->text($input, 'code', 8, true);
        $error = new MobileAccountException('Code invalide ou expiré.', 422, 'invalid_code');
        if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !preg_match('/^[0-9]{8}$/D', $code)) throw $error;
        $affected = $this->change('UPDATE mobile_challenges SET attempts = attempts + 1 WHERE id = ? AND purpose = ? AND consumed_at IS NULL AND expires_at > ? AND attempts < 5', array($id, $purpose, $this->date()));
        if (!$affected) throw $error;
        $challenge = $this->row('SELECT * FROM mobile_challenges WHERE id = ?', array($id));
        $user = $this->user($challenge->user_id);
        if (!$user || ($userId !== null && intval($userId) !== intval($user->user_id)) || !hash_equals($challenge->credential_stamp, AccountSecurity::stamp($user))
            || (in_array($purpose, array('register', 'reset'), true) && strcasecmp($challenge->target_email, $user->email) !== 0)
            || !hash_equals($challenge->code_hash, hash('sha256', $id . ':' . $code))) throw $error;
        $affected = $this->change('UPDATE mobile_challenges SET consumed_at = ? WHERE id = ? AND consumed_at IS NULL AND expires_at > ?', array($this->date(), $id, $this->date()));
        if (!$affected) throw $error;
        return array($challenge, $user);
    }

    public function register($input, $ip)
    {
        $this->throttle('register-ip', $ip, 5, 3600);
        $username = trim($this->text($input, 'username', $this->maxLength('username', 25), true));
        if (!preg_match('/^[A-Za-z0-9_@-]+$/D', $username) || (function_exists('AuthorisedLogin') && !AuthorisedLogin($username))) throw new MobileAccountException('Pseudo non autorisé.');
        $email = $this->email($input);
        $password = $this->newPassword($input);
        $existing = $this->findUser($username);
        if ($existing) {
            // A pending registration can be resumed without storing its password in the app.
            if (intval($existing->level) === 98
                && hash_equals(mb_strtolower($existing->email, 'UTF-8'), mb_strtolower($email, 'UTF-8'))
                && AccountSecurity::verifyPassword($password, $existing)) {
                $this->throttle('register-resend', $existing->user_id, 1, 60);
                return $this->challenge($existing, 'register', $existing->email);
            }
            throw new MobileAccountException('Ce pseudo est indisponible.', 409, 'username_unavailable');
        }
        try {
            $this->change("INSERT INTO users (username, password, password_v2, email, level) VALUES (?, 'migrated', ?, ?, 98)", array($username, AccountSecurity::hashPassword($password), $email));
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) throw new MobileAccountException('Ce pseudo est indisponible.', 409, 'username_unavailable');
            throw $e;
        }
        $user = $this->user($this->db->insert_id);
        return $this->challenge($user, 'register', $email);
    }
    public function verifyRegistration($input)
    {
        list($challenge, $user) = $this->consume($input, 'register');
        if (intval($user->level) !== 98) throw new MobileAccountException('Confirmation invalide.');
        $changed = $this->change("UPDATE users SET level = 2, email_verified_address = email, email_verified_at = ?, LAST_UPDATE = LAST_UPDATE
            WHERE user_id = ? AND level = 98 AND email = ? AND password = ? AND COALESCE(password_v2, '') = ?",
            array($this->date(), $user->user_id, $challenge->target_email, $user->password, $user->password_v2 ?? ''));
        if (!$changed) throw new MobileAccountException('Le compte a changé. Recommencez votre demande.', 409, 'account_changed');
        return $this->user($user->user_id);
    }
    public function createFederatedUser($username, $email, $trusted)
    {
        $username = trim($this->text(array('username' => $username), 'username', $this->maxLength('username', 25), true));
        if (!preg_match('/^[A-Za-z0-9_@-]+$/D', $username) || (function_exists('AuthorisedLogin') && !AuthorisedLogin($username))) throw new MobileAccountException('Pseudo non autorisé.');
        $email = $this->email(array('email' => $email));
        try {
            $this->change("INSERT INTO users (username, password, password_v2, email, level, email_verified_address, email_verified_at) VALUES (?, 'federated', NULL, ?, ?, ?, ?)",
                array($username, $email, $trusted ? 2 : 98, $trusted ? $email : null, $trusted ? $this->date() : null));
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === 1062) throw new MobileAccountException('Ce pseudo est indisponible.', 409, 'username_unavailable');
            throw $e;
        }
        return $this->user($this->db->insert_id);
    }
    public function federatedRegistrationCode($user)
    {
        if (intval($user->level) !== 98 || $user->password !== 'federated') throw new MobileAccountException('Inscription invalide.');
        $this->throttle('register-resend', $user->user_id, 1, 60);
        return $this->challenge($user, 'register', $user->email);
    }
    /** Re-issue a registration confirmation code for a pending account (admin action). */
    public function resendRegistrationCode($user)
    {
        if (!$user || intval($user->level) !== 98) throw new MobileAccountException('Ce compte n’est pas en attente de validation.');
        return $this->challenge($user, 'register', $user->email);
    }
    public function forgotLogin($input, $ip)
    {
        // Also works on the website before the mobile tables are deployed.
        if (BDO_MOBILE_API_ENABLED) $this->throttle('forgot-login-ip', $ip, 10, 3600);
        $email = $this->email($input);
        if (BDO_MOBILE_API_ENABLED) $this->throttle('forgot-login-email', mb_strtolower($email, 'UTF-8'), 3, 3600);
        $statement = $this->execute('SELECT username FROM users WHERE email = ? AND level < 98 ORDER BY username', array($email));
        $result = $statement->get_result();
        $pseudos = array();
        while ($user = $result->fetch_object()) $pseudos[] = htmlspecialchars($user->username, ENT_QUOTES, 'UTF-8');
        $statement->close();
        if ($pseudos) {
            $url = htmlspecialchars(rtrim(BDO_URL, '/'), ENT_QUOTES, 'UTF-8');
            $body = '<p>Bonjour,</p><p>Suite à votre demande, voici les pseudos des comptes BDovore actifs associés à votre adresse e-mail :</p>'
                . '<ul><li>' . implode('</li><li>', $pseudos) . '</li></ul>'
                . '<p>Vous pouvez <a href="' . $url . '/compte/connexion">vous connecter à BDovore</a> avec votre pseudo et votre mot de passe.</p>'
                . '<p>Si vous avez aussi oublié votre mot de passe, <a href="' . $url . '/compte/forgotpass">demandez sa réinitialisation</a> avec le pseudo de votre choix et cette adresse e-mail.</p>'
                . '<p>Si vous n’êtes pas à l’origine de cette demande, ignorez ce message. Vos comptes restent inchangés.</p><p>L’équipe BDovore</p>';
            if (!call_user_func($this->sendMail, $email, 'Vos pseudos BDovore', $body)) {
                throw new MobileAccountException('L’e-mail n’a pas pu être envoyé. Réessayez plus tard.', 503, 'mail_unavailable');
            }
        }
        return array('message' => 'Si cette adresse est associée à un ou plusieurs comptes BDovore actifs, un e-mail contenant leurs pseudos a été envoyé. Pensez à vérifier vos courriers indésirables.');
    }
    public function forgotPassword($input, $ip)
    {
        $this->throttle('reset-ip', $ip, 10, 3600);
        $username = trim($this->text($input, 'username', 100, true));
        $email = $this->email($input);
        $this->throttle('reset-user', mb_strtolower($username, 'UTF-8'), 3, 3600);
        $user = $this->findUser($username);
        // Match the existing pseudo + email recovery semantics; also allow pending registrations (level 98) to recover and activate.
        if ($user && intval($user->level) <= 98 && strcasecmp($user->email, $email) === 0) return $this->challenge($user, 'reset', $user->email);
        password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT, array('cost' => 12));
        return array('challenge_id' => bin2hex(random_bytes(16)), 'message' => 'Si les informations correspondent à un compte, un code a été envoyé par e-mail.');
    }
    public function resetPassword($input)
    {
        $password = $this->newPassword($input);
        list($challenge, $user) = $this->consume($input, 'reset');
        if (intval($user->level) > 98) throw new MobileAccountException('Code invalide ou expiré.');
        $wasPending = intval($user->level) === 98;
        $this->setPassword($user, $password);
        if ($wasPending) {
            $this->change(
                'UPDATE users SET level = 2, email_verified_address = email, email_verified_at = ?, LAST_UPDATE = LAST_UPDATE WHERE user_id = ? AND level = 98 AND email = ?',
                array($this->date(), $user->user_id, $challenge->target_email)
            );
        }
        // Recovery must also remove a provider an attacker may have linked.
        require_once __DIR__ . '/SocialAccount.php';
        SocialAccount::forgetUser($this->db, $user->user_id);
        return array('user' => $this->user($user->user_id), 'activated' => $wasPending);
    }
    private function requirePassword($user, $input)
    {
        $this->throttle('sensitive-user', $user->user_id, 10, 900);
        $password = $this->text($input, 'current_password', 4096, true);
        if (!AccountSecurity::verifyPassword($password, $user)) $this->denied();
    }
    private function setPassword($user, $password)
    {
        $changed = $this->change("UPDATE users SET password_v2 = ?, password = 'migrated', API_TOKEN = NULL, DATE_TOKEN = NULL, LAST_UPDATE = LAST_UPDATE WHERE user_id = ? AND COALESCE(password_v2, '') = ? AND password = ? AND email = ?",
            array(AccountSecurity::hashPassword($password), $user->user_id, $user->password_v2 ?? '', $user->password, $user->email));
        if (!$changed) throw new MobileAccountException('Le compte a changé. Veuillez vous reconnecter.', 409, 'account_changed');
        $this->revokeAll($user->user_id);
        call_user_func($this->sendMail, $user->email, 'Votre mot de passe BDovore a été modifié', "Votre mot de passe BDovore a été modifié. Si vous n'êtes pas à l'origine de cette modification, contactez l'équipe BDovore.");
    }
    public function changePassword($user, $input)
    {
        $this->requirePassword($user, $input);
        $this->setPassword($user, $this->newPassword($input));
    }
    public function initialPassword($user, $input)
    {
        if (!empty($user->password_v2) || $user->password !== 'federated') throw new MobileAccountException('Utilisez le changement de mot de passe habituel.');
        $this->setPassword($user, $this->newPassword($input));
    }
    public function notifySocialLink($user, $provider)
    {
        try { call_user_func($this->sendMail, $user->email, 'Nouvelle connexion associée à votre compte BDovore', "Une connexion " . ($provider === 'apple' ? 'Apple' : 'Google') . " a été associée au compte BDovore " . $user->username . ".\nSi vous n'êtes pas à l'origine de cette opération, réinitialisez votre mot de passe BDovore pour supprimer ces associations et révoquer les accès."); }
        catch (Throwable $e) { error_log('[account] security_notice_unavailable'); }
    }
    public function requestEmail($user, $input)
    {
        $this->requirePassword($user, $input);
        $this->throttle('email-user', $user->user_id, 3, 3600);
        $email = $this->email($input);
        return $this->challenge($user, 'email', $email);
    }
    public function confirmEmail($user, $input)
    {
        list($challenge, $user) = $this->consume($input, 'email', $user->user_id);
        $changed = $this->change("UPDATE users SET email = ?, email_verified_address = ?, email_verified_at = ?, LAST_UPDATE = LAST_UPDATE
            WHERE user_id = ? AND level < 98 AND email = ? AND password = ? AND COALESCE(password_v2, '') = ?",
            array($challenge->target_email, $challenge->target_email, $this->date(), $user->user_id, $user->email, $user->password, $user->password_v2 ?? ''));
        if (!$changed) throw new MobileAccountException('Le compte a changé. Recommencez votre demande.', 409, 'account_changed');
        $this->change("UPDATE mobile_challenges SET consumed_at = ? WHERE user_id = ? AND purpose = 'reset' AND consumed_at IS NULL", array($this->date(), $user->user_id));
        $this->change('DELETE FROM password_reset_tokens WHERE user_id = ?', array($user->user_id));
        if (strcasecmp($user->email, $challenge->target_email) !== 0) {
            try { call_user_func($this->sendMail, $user->email, 'Votre adresse BDovore a été modifiée', "Votre adresse e-mail BDovore a été modifiée. Si vous n'êtes pas à l'origine de cette modification, contactez l'équipe BDovore."); }
            catch (Throwable $e) { error_log('[account] security_notice_unavailable'); }
        }
        return $this->profile($this->user($user->user_id));
    }
    public function prepareDeletion($user, $input)
    {
        $this->requirePassword($user, $input);
        if (intval($user->level) < 2) throw new MobileAccountException('La suppression des comptes administrateurs nécessite une intervention sur le site.', 403, 'protected_account');
        $this->revokeAll($user->user_id);
    }
    public function ticket($session, $input)
    {
        $destination = AccountSecurity::webDestination($input);
        $token = bin2hex(random_bytes(32));
        $this->change('INSERT INTO mobile_web_tickets (token_hash, session_id, destination, expires_at) VALUES (?, ?, ?, ?)',
            array(hash('sha256', $token), $session->id, $destination, $this->date($this->now() + 60)));
        return array('url' => rtrim(BDO_URL, '/') . '/apiauth/openweb?ticket=' . $token);
    }
    public function consumeTicket($token)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) throw new MobileAccountException('Lien invalide ou expiré.', 401, 'invalid_ticket');
        $hash = hash('sha256', $token);
        if (!$this->change('UPDATE mobile_web_tickets SET consumed_at = ? WHERE token_hash = ? AND consumed_at IS NULL AND expires_at > ?', array($this->date(), $hash, $this->date()))) {
            throw new MobileAccountException('Lien invalide ou expiré.', 401, 'invalid_ticket');
        }
        $ticket = $this->row('SELECT t.destination, s.token_hash FROM mobile_web_tickets t JOIN mobile_sessions s ON s.id = t.session_id WHERE t.token_hash = ?', array($hash));
        if (!$ticket) throw new MobileAccountException('Lien invalide ou expiré.', 401, 'invalid_ticket');
        $context = $this->sessionByHash($ticket->token_hash);
        return array('user' => $context['user'], 'destination' => $ticket->destination);
    }
}
