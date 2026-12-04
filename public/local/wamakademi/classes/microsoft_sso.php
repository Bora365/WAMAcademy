<?php
// This file is part of Moodle - http://moodle.org/
//
// Yerel WAM Akademi — Microsoft ile giriş (genel istemci, PKCE).

namespace local_wamakademi;

defined('MOODLE_INTERNAL') || die();

/**
 * Toplantı uygulamasıyla aynı kiracıdaki genel istemci.
 * İstemci parolası yok; kod değişimi PKCE ile yapılır.
 */
final class microsoft_sso {

    /** Toplantı uygulamasındaki uygulama kimliği. */
    private const CLIENT_ID = '74975aa3-4e6e-4f85-ab6a-30dd4ee7380c';

    /** Tek kiracı. */
    private const TENANT_ID = '5f834ae1-f853-4875-8ef2-4b6c5a7fda98';

    private const SCOPES = 'openid profile email';

    /**
     * Bu akış yalnızca yerel kökte çalışır.
     */
    public static function is_local(): bool {
        global $CFG;
        $host = (string) parse_url($CFG->wwwroot ?? '', PHP_URL_HOST);
        return in_array($host, ['localhost', '127.0.0.1'], true);
    }

    /**
     * Microsoft'a gidecek yetkilendirme adresini hazırlar.
     *
     * @param string $wantsurl Girişten sonra dönülecek yerel adres.
     */
    public static function begin(string $wantsurl = ''): \moodle_url {
        global $SESSION;

        if (!self::is_local()) {
            throw new \moodle_exception('invalidaccess', 'error');
        }

        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $state = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');

        $SESSION->wam_ms_state = $state;
        $SESSION->wam_ms_verifier = $verifier;
        $SESSION->wam_ms_wantsurl = $wantsurl;

        return new \moodle_url('https://login.microsoftonline.com/' . self::TENANT_ID . '/oauth2/v2.0/authorize', [
            'client_id' => self::CLIENT_ID,
            'response_type' => 'code',
            'redirect_uri' => self::redirect_uri(),
            'response_mode' => 'query',
            'scope' => self::SCOPES,
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ]);
    }

    /**
     * Microsoft dönüşünü tamamlar ve oturumu açar.
     *
     * @param string $code
     * @param string $state
     * @param string $error
     * @param string $errordesc
     */
    public static function finish(string $code, string $state, string $error, string $errordesc): void {
        global $SESSION, $DB, $CFG;

        require_once($CFG->libdir . '/filelib.php');

        if (!self::is_local()) {
            throw new \moodle_exception('invalidaccess', 'error');
        }

        $expected = $SESSION->wam_ms_state ?? '';
        $verifier = $SESSION->wam_ms_verifier ?? '';
        $wantsurl = $SESSION->wam_ms_wantsurl ?? '';
        unset($SESSION->wam_ms_state, $SESSION->wam_ms_verifier, $SESSION->wam_ms_wantsurl);

        if ($error !== '') {
            self::fail(self::microsoft_error($error, $errordesc));
        }
        if ($expected === '' || $verifier === '' || !hash_equals($expected, $state) || $code === '') {
            self::fail('Microsoft girişi doğrulanamadı. Yeniden deneyin.');
        }

        $token = self::exchange($code, $verifier);
        $profile = self::userinfo($token);
        $email = strtolower(trim((string) ($profile['email'] ?? $profile['preferred_username'] ?? '')));
        if ($email === '' || strpos($email, '@') === false) {
            self::fail('Microsoft hesabında e-posta görünmüyor. Giriş tamamlanamadı.');
        }
        if (email_is_not_allowed($email)) {
            self::fail('Bu e-posta adresi sitede kabul edilmiyor.');
        }

        $user = $DB->get_record_sql(
            "SELECT *
               FROM {user}
              WHERE email = :email AND deleted = 0 AND mnethostid = :host
           ORDER BY suspended ASC, timecreated DESC",
            ['email' => $email, 'host' => $CFG->mnet_localhost_id],
            IGNORE_MULTIPLE
        );

        if ($user && !empty($user->suspended)) {
            self::fail('Bu hesap askıda. Giriş yapılamaz.');
        }

        if (!$user) {
            $user = self::create_user($email, $profile);
        }

        complete_user_login($user);
        if ($wantsurl !== '') {
            redirect(new \moodle_url($wantsurl));
        }
        redirect(new \moodle_url('/local/wamakademi/index.php'));
    }

    /**
     * Kayıtlı yönlendirme adresi.
     */
    public static function redirect_uri(): string {
        return (new \moodle_url('/local/wamakademi/microsoft_callback.php'))->out(false);
    }

    /**
     * @param string $code
     * @param string $verifier
     * @return string access token
     */
    private static function exchange(string $code, string $verifier): string {
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 20]);
        $response = $curl->post(
            'https://login.microsoftonline.com/' . self::TENANT_ID . '/oauth2/v2.0/token',
            [
                'client_id' => self::CLIENT_ID,
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => self::redirect_uri(),
                'code_verifier' => $verifier,
                'scope' => self::SCOPES,
            ]
        );
        $data = json_decode($response ?: '', true);
        if (empty($data['access_token'])) {
            $detail = is_array($data) ? (string) ($data['error_description'] ?? $data['error'] ?? '') : '';
            self::fail(self::microsoft_error((string) ($data['error'] ?? ''), $detail));
        }
        return (string) $data['access_token'];
    }

    /**
     * @param string $token
     * @return array
     */
    private static function userinfo(string $token): array {
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 20]);
        $curl->setHeader('Authorization: Bearer ' . $token);
        $response = $curl->get('https://graph.microsoft.com/oidc/userinfo');
        $data = json_decode($response ?: '', true);
        if (!is_array($data) || empty($data['sub'])) {
            self::fail('Microsoft profili okunamadı.');
        }
        return $data;
    }

    /**
     * @param string $email
     * @param array $profile
     * @return \stdClass
     */
    private static function create_user(string $email, array $profile): \stdClass {
        global $CFG, $DB;

        if (!empty($CFG->authpreventaccountcreation)) {
            self::fail('Bu e-posta ile kayıtlı bir hesap yok.');
        }

        $firstname = trim((string) ($profile['given_name'] ?? ''));
        $lastname = trim((string) ($profile['family_name'] ?? ''));
        if ($firstname === '' || $lastname === '') {
            $name = trim((string) ($profile['name'] ?? ''));
            $parts = preg_split('/\s+/', $name, 2) ?: [];
            $firstname = $firstname !== '' ? $firstname : ($parts[0] ?? 'Kullanıcı');
            $lastname = $lastname !== '' ? $lastname : ($parts[1] ?? 'Microsoft');
        }

        require_once($CFG->dirroot . '/user/lib.php');
        $username = self::unique_username($email);
        $user = (object) [
            'auth' => 'manual',
            'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
            'username' => $username,
            'password' => bin2hex(random_bytes(18)),
            'firstname' => $firstname,
            'lastname' => $lastname,
            'email' => $email,
            'lang' => 'tr',
            'calendartype' => $CFG->calendartype ?? 'gregorian',
        ];
        $userid = user_create_user($user, true, false);
        return $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
    }

    /**
     * @param string $email
     */
    private static function unique_username(string $email): string {
        $base = \core_user::clean_field(strtolower($email), 'username');
        if ($base === '' || $base === 'guest') {
            $base = 'ms' . substr(sha1($email), 0, 10);
        }
        $username = $base;
        $i = 1;
        while (\core_user::get_user_by_username($username)) {
            $i++;
            $suffix = (string) $i;
            $username = \core_user::clean_field(substr($base, 0, 100 - strlen($suffix)) . $suffix, 'username');
        }
        return $username;
    }

    /**
     * @param string $error
     * @param string $description
     */
    private static function microsoft_error(string $error, string $description): string {
        $text = strtolower($error . ' ' . $description);
        if (strpos($text, 'aadsts50011') !== false || strpos($text, 'redirect_uri') !== false) {
            return 'Microsoft bu yerel adresi henüz tanımıyor. Entra uygulamasına şu yönlendirme eklenmeli: ' . self::redirect_uri();
        }
        return 'Microsoft ile giriş tamamlanamadı. Yeniden deneyin.';
    }

    /**
     * @param string $message
     * @return never
     */
    private static function fail(string $message): void {
        global $SESSION;
        $SESSION->loginerrormsg = $message;
        redirect(new \moodle_url('/login/index.php'));
    }
}
