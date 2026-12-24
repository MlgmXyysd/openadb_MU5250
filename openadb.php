<?php
/**
 *
 *    Copyright (C) 2002-2026 NekoYuzu (MlgmXyysd) All Rights Reserved.
 *    Copyright (C) 2013-2026 MeowCat Studio All Rights Reserved.
 *    Copyright (C) 2020-2026 Meow Mobile All Rights Reserved.
 *
 */

/**
 *
 * ZTE 5G Mobile Wi-Fi U60 Pro MU5250 Debug Port Enabler (openadb)
 *
 * Environment requirement:
 *   - PHP 8.0+
 *   - Curl Extension
 *   - OpenSSL Extension
 *   - Zlib Extension
 *
 * @author MlgmXyysd
 * @version 1.2.1
 *
 * All copyright in the software is not allowed to be deleted
 * or changed without permission.
 *
 */

/***********************
 *    Configs Start    *
 ***********************/

// Gateway address
$Gateway = getenv("ZTE_GATEWAY") ?: "192.168.8.1";

// Admin password
$Password = getenv("ROUTER_PW") ?: "";

// Backup-key suffix
// Current SDX75 / MU5250 suffix; --suffix or ZTE_BACKUP_SUFFIX can override it.
$Suffix = getenv("ZTE_BACKUP_SUFFIX") ?: "zteSDX75*11Mbb2@1";

/*********************
 *    Configs End    *
 *********************/

/***************************************
 *               WARNING               *
 *    Do NOT modify the codes below    *
 *               WARNING               *
 ***************************************/

/*************************
 *    Functions Start    *
 *************************/

class OpenAdbException extends RuntimeException
{
}

/**
 * Formatted log
 * @param  $m  string  optional  Message
 * @param  $c  string  optional  Color
 * @param  $p  string  optional  Indicator
 * @param  $t  string  optional  Type (Level)
 * @author NekoYuzu (MlgmXyysd)
 * @date   2024/04/14 14:00:03
 */

function logf(string $m = "", string $c = "", string $p = "-", string $t = "I"): void
{
	$c = match (strtoupper($c)) {
		"R" => "\033[31m",
		"G" => "\033[32m",
		"Y" => "\033[33m",
		default => "",
	};
	$t = match (strtoupper($t)) {
		"W" => "WARN",
		"E" => "ERROR",
		default => "INFO",
	};
	print(date("[Y-m-d] [H:i:s]") . " [" . $t . "] " . $p . " " . $c . $m . "\033[0m" . PHP_EOL);
}

function usage(): void
{
	logf("Usage: php openadb.php [options]", "y", "*");
	logf("  --gateway=ADDR       device address (default 192.168.8.1)", "y", "*");
	logf("  --password=PW        Web administrator password (or ROUTER_PW env)", "y", "*");
	logf("  --suffix=SUFFIX      override backup-key suffix (default built in)", "y", "*");
	logf("  --help               show this help", "y", "*");
	logf("Legacy zwrt_bsp.usb.set is tried first; it is effective only for the current boot.", "y", "*");
	logf("If that method is missing, the backup/restore flow runs automatically.", "y", "*");
}

/*************************
 *    HTTP / ubus class  *
 *************************/

class OpenAdbHttp
{
	private string $base;
	private string $origin;
	private string $referer;
	private string $cookieFile;
	private int $timeout;
	private int $connectTimeout;

	public function __construct(string $gateway, string $cookieFile, int $timeout = 30, int $connectTimeout = 3)
	{
		$this->base = str_contains($gateway, "://") ? rtrim($gateway, "/") : "http://" . rtrim($gateway, "/");
		// Origin and Referer follow the actual Web UI scheme (http or https).
		$this->origin = $this->base;
		$this->referer = $this->base . "/";
		$this->cookieFile = $cookieFile;
		$this->timeout = $timeout;
		$this->connectTimeout = $connectTimeout;
	}

	/**
	 * Raw curl request shared by ubus / backup download / upload.
	 * @return array{status:int,body:string,errno:int,error:string}
	 */
	private function request(string $url, string $method, ?string $body = null, array $headers = [], ?int $timeout = null, ?int $connectTimeout = null): array
	{
		$curl = curl_init();
		$options = [
			CURLOPT_URL => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_ENCODING => "",
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => false,
			CURLOPT_MAXREDIRS => 5,
			CURLOPT_CONNECTTIMEOUT => $connectTimeout ?? $this->connectTimeout,
			CURLOPT_TIMEOUT => $timeout ?? $this->timeout,
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_COOKIEJAR => $this->cookieFile,
			CURLOPT_COOKIEFILE => $this->cookieFile,
		];
		if ($body !== null) {
			$options[CURLOPT_POSTFIELDS] = $body;
		}
		curl_setopt_array($curl, $options);
		$response = curl_exec($curl);
		$info = curl_getinfo($curl);
		$errno = curl_errno($curl);
		$error = curl_error($curl);
		curl_close($curl);
		if ($response === false) {
			return [
				"status" => (int)($info["http_code"] ?? 0),
				"body" => "",
				"errno" => $errno,
				"error" => $error,
			];
		}
		return [
			"status" => (int)($info["http_code"] ?? 0),
			"body" => $response,
			"errno" => 0,
			"error" => "",
		];
	}

	/**
	 * ubus JSON-RPC call through the authenticated web endpoint.
	 */
	public function call(string $object, string $method, array $params = [], ?string $explicitSession = null, bool $zMode = false): array
	{
		// ubus expects an empty argument list as a JSON object ({}), not [].
		$paramValue = $params === [] ? new stdClass() : $params;
		$zTag = $object === "uci" ? (string)($params["config"] ?? "") : $method;
		$loggedIn = $this->session !== null && $explicitSession === null;
		$payload = [[
			"jsonrpc" => "2.0",
			"id" => 1,
			"method" => "call",
			"params" => [$explicitSession ?? $this->session, $object, $method, $paramValue],
		]];
		$body = json_encode($payload, JSON_UNESCAPED_SLASHES);
		$url = $this->base . "/ubus/?t=" . floor(microtime(true) * 1000);
		$res = $this->request($url, "POST", $body, [
			"Content-Type: application/json",
			"Accept: application/json, text/javascript, */*; q=0.01",
			"Origin: " . $this->origin,
			"X-Requested-With: XMLHttpRequest",
			"Referer: " . $this->referer,
			"Z-Mode: " . (($zMode && $loggedIn) ? "1" : "0"),
			"Z-Tag: " . $zTag,
		]);
		if ($res["errno"] !== 0) {
			throw new OpenAdbException("ubus request failed: " . $res["error"]);
		}
		if ($res["status"] !== 200) {
			throw new OpenAdbException("ubus request returned HTTP " . $res["status"]);
		}
		$decoded = json_decode($res["body"], true);
		if (!is_array($decoded) || !isset($decoded[0]["result"])) {
			throw new OpenAdbException("unexpected ubus response: " . substr($res["body"], 0, 300));
		}
		return $decoded;
	}

	public ?string $session = null;

	public function login(string $password): void
	{
		$zero = str_repeat("0", 32);
		$saltResp = $this->call("zwrt_web", "web_login_info", [], $zero);
		$salt = $saltResp[0]["result"][1]["zte_web_sault"] ?? null;
		if (!is_string($salt) || $salt === "") {
			throw new OpenAdbException("failed to get login salt");
		}
		$inner = strtoupper(hash("sha256", $password));
		$digest = strtoupper(hash("sha256", $inner . $salt));
		$loginResp = $this->call("zwrt_web", "web_login", ["password" => $digest], $zero);
		$session = $loginResp[0]["result"][1]["ubus_rpc_session"] ?? null;
		if (!is_string($session) || $session === "") {
			throw new OpenAdbException("login failed (wrong admin password?)");
		}
		$this->session = $session;
	}

	public function getBinary(string $path, int $timeout = 60): string
	{
		$res = $this->request($this->base . $path, "GET", null, [
			"Accept: */*",
			"Origin: " . $this->origin,
			"X-Requested-With: XMLHttpRequest",
			"Referer: " . $this->referer,
		], $timeout);
		if ($res["errno"] !== 0) {
			throw new OpenAdbException("GET $path failed: " . $res["error"]);
		}
		if ($res["status"] !== 200) {
			throw new OpenAdbException("GET $path returned HTTP " . $res["status"]);
		}
		return $res["body"];
	}

	public function uploadBackup(string $data): array
	{
		$boundary = "----openadb" . bin2hex(random_bytes(8));
		$body = "--" . $boundary . "\r\n"
			. "Content-Disposition: form-data; name=\"filename\"\r\n\r\n"
			. "/tmp/back_parameter\r\n"
			. "--" . $boundary . "\r\n"
			. "Content-Disposition: form-data; name=\"filedata\"; filename=\"back_parameter\"\r\n"
			. "Content-Type: application/octet-stream\r\n\r\n"
			. $data . "\r\n"
			. "--" . $boundary . "--\r\n";
		$res = $this->request($this->base . "/cgi-bin/cgi-upload", "POST", $body, [
			"Content-Type: multipart/form-data; boundary=" . $boundary,
			"Accept: */*",
			"Origin: " . $this->origin,
			"X-Requested-With: XMLHttpRequest",
			"Referer: " . $this->referer,
			"Expect:",
		], 120);
		if ($res["errno"] !== 0) {
			throw new OpenAdbException("upload failed: " . $res["error"]);
		}
		if ($res["status"] !== 200) {
			throw new OpenAdbException("upload returned HTTP " . $res["status"]);
		}
		$decoded = json_decode($res["body"], true);
		if (!is_array($decoded)) {
			throw new OpenAdbException("unexpected upload response: " . substr($res["body"], 0, 300));
		}
		return $decoded;
	}
}

/***********************
 *  OpenSSL EVP crypt  *
 ***********************/

function evp_bytes_to_key(string $password, string $salt, int $keyLen = 24, int $ivLen = 8): array
{
	$out = "";
	$block = "";
	while (strlen($out) < $keyLen + $ivLen) {
		$block = hash("sha256", $block . $password . $salt, true);
		$out .= $block;
	}
	return [substr($out, 0, $keyLen), substr($out, $keyLen, $ivLen)];
}

function decrypt_backup(string $data, string $password): string
{
	if (strlen($data) < 24 || substr($data, 0, 8) !== "Salted__") {
		throw new OpenAdbException("backup is not an OpenSSL Salted__ file");
	}
	$salt = substr($data, 8, 8);
	$ciphertext = substr($data, 16);
	[$key, $iv] = evp_bytes_to_key($password, $salt);
	$plain = openssl_decrypt($ciphertext, "des-ede3-cbc", $key, OPENSSL_RAW_DATA, $iv);
	if ($plain === false) {
		throw new OpenAdbException("backup decryption failed (wrong suffix or corrupted backup)");
	}
	return $plain;
}

function encrypt_backup(string $data, string $password): string
{
	$salt = random_bytes(8);
	[$key, $iv] = evp_bytes_to_key($password, $salt);
	$ciphertext = openssl_encrypt($data, "des-ede3-cbc", $key, OPENSSL_RAW_DATA, $iv);
	if ($ciphertext === false) {
		throw new OpenAdbException("backup encryption failed (openssl des-ede3-cbc unavailable)");
	}
	return "Salted__" . $salt . $ciphertext;
}

/***********************
 *    Tar (USTAR/PAX)  *
 ***********************/

function tar_field(string $header, int $offset, int $length): string
{
	return rtrim(substr($header, $offset, $length), "\0");
}

function tar_parse_size(string $field): int
{
	if ($field === "") {
		return 0;
	}
	if ((ord($field[0]) & 0x80) !== 0) {
		// GNU base-256 number (we only need to read/write normal sizes, but
		// handle it so other backup variants can be parsed).
		$n = 0;
		$len = strlen($field);
		for ($i = 1; $i < $len; $i++) {
			$n = ($n << 8) | ord($field[$i]);
		}
		return $n;
	}
	$s = trim($field, " \0");
	if ($s === "") {
		return 0;
	}
	return intval($s, 8);
}

function tar_parse_pax(string $data): array
{
	$out = [];
	$p = 0;
	$len = strlen($data);
	while ($p < $len) {
		$sp = strpos($data, " ", $p);
		if ($sp === false) {
			break;
		}
		$recLen = (int)substr($data, $p, $sp - $p);
		if ($recLen <= 0 || $p + $recLen > $len) {
			break;
		}
		$rec = substr($data, $p, $recLen);
		$body = rtrim(substr($rec, $sp - $p + 1), "\n");
		$eq = strpos($body, "=");
		if ($eq !== false) {
			$out[substr($body, 0, $eq)] = substr($body, $eq + 1);
		}
		$p += $recLen;
	}
	return $out;
}

/**
 * Parse a raw (uncompressed) tar into its entries.
 *
 * All entries, including GNU longname / PAX extension headers, are preserved
 * so the archive can be rebuilt without changing unrelated metadata.
 */
function tar_read_entries(string $raw): array
{
	$entries = [];
	$len = strlen($raw);
	$pos = 0;
	$pendingName = null;
	$pendingPax = [];
	$zeroBlock = str_repeat("\0", 512);
	while ($pos + 512 <= $len) {
		$header = substr($raw, $pos, 512);
		if ($header === $zeroBlock) {
			break;
		}
		$pos += 512;
		$size = tar_parse_size(substr($header, 124, 12));
		$type = $header[156] ?? "\0";
		if ($type === "\0") {
			$type = "0";
		}
		$dataLen = (int)(ceil($size / 512) * 512);
		$data = $dataLen > 0 ? substr($raw, $pos, $size) : "";
		$pos += $dataLen;

		$name = tar_field($header, 0, 100);
		$prefix = trim(substr($header, 345, 155), "\0");
		if ($prefix !== "") {
			$name = $prefix . "/" . $name;
		}

		$entry = [
			"header" => $header,
			"type" => $type,
			"name" => $name,
			"size" => $size,
			"data" => $data,
		];

		if ($type === "L") {
			// GNU long name for the next member.
			$pendingName = rtrim($data, "\0");
			$entries[] = $entry;
			continue;
		}
		if ($type === "x" || $type === "g") {
			$pax = tar_parse_pax($data);
			if (isset($pax["path"])) {
				$pendingPax["path"] = $pax["path"];
			}
			$entries[] = $entry;
			continue;
		}
		if (isset($pendingPax["path"])) {
			$entry["name"] = $pendingPax["path"];
			$pendingPax = [];
		} elseif ($pendingName !== null) {
			$entry["name"] = $pendingName;
			$pendingName = null;
		}
		$entries[] = $entry;
	}
	return $entries;
}

function tar_pad(string $data): string
{
	$mod = strlen($data) % 512;
	return $mod === 0 ? $data : $data . str_repeat("\0", 512 - $mod);
}

function tar_header_with_size(string $header, int $newSize): string
{
	$header = substr_replace($header, sprintf("%011o\0", $newSize), 124, 12);
	$header = substr_replace($header, "        ", 148, 8);
	$sum = 0;
	for ($i = 0; $i < 512; $i++) {
		$sum += ord($header[$i]);
	}
	return substr_replace($header, sprintf("%06o\0 ", $sum), 148, 8);
}

/**
 * Rebuild a raw tar, optionally replacing content for named regular files.
 * @param array<string,string> $replacements name => new content
 */
function tar_build_entries(array $entries, array $replacements = []): string
{
	$out = "";
	foreach ($entries as $entry) {
		$header = $entry["header"];
		$data = $entry["data"];
		if (array_key_exists($entry["name"], $replacements)) {
			$data = $replacements[$entry["name"]];
			$header = tar_header_with_size($header, strlen($data));
		}
		$out .= $header . tar_pad($data);
	}
	return $out . str_repeat("\0", 1024);
}

function find_entry(array $entries, string $target): ?array
{
	$normTarget = ltrim($target, "./");
	foreach ($entries as $entry) {
		if (ltrim($entry["name"], "./") === $normTarget) {
			return $entry;
		}
	}
	return null;
}

function name_is(array $entry, string $target): bool
{
	return ltrim($entry["name"], "./") === ltrim($target, "./");
}

/***********************
 *    Backup patch     *
 ***********************/

/**
 * @return array{already:bool,payload:string,original?:string,patched?:string,innerGz?:string,newInnerGz?:string}
 */
function build_patched_backup(string $encryptedBackup, string $password): array
{
	$work = [];
	$outerGz = decrypt_backup($encryptedBackup, $password);
	if (substr($outerGz, 0, 2) !== "\x1f\x8b") {
		throw new OpenAdbException("decrypted backup is not gzip data");
	}
	$outerRaw = @gzdecode($outerGz);
	if ($outerRaw === false) {
		throw new OpenAdbException("cannot decompress outer backup tgz");
	}
	$outerEntries = tar_read_entries($outerRaw);

	$innerName = null;
	$md5Name = null;
	$innerGz = null;
	$md5Text = null;
	foreach ($outerEntries as $entry) {
		if (name_is($entry, "tmp/back_parameter_r1.tgz") && $entry["type"] === "0") {
			$innerName = $entry["name"];
			$innerGz = $entry["data"];
		}
		if (name_is($entry, "tmp/back_parameter_r.md5") && $entry["type"] === "0") {
			$md5Name = $entry["name"];
			$md5Text = $entry["data"];
		}
	}
	if ($innerName === null || $innerGz === null || $md5Name === null || $md5Text === null) {
		throw new OpenAdbException("unexpected outer backup layout (missing tgz or md5)");
	}
	$innerActualMd5 = md5($innerGz);
	if (trim($md5Text) !== $innerActualMd5) {
		throw new OpenAdbException("backup inner md5 mismatch; refusing to patch");
	}

	$innerRaw = @gzdecode($innerGz);
	if ($innerRaw === false) {
		throw new OpenAdbException("cannot decompress inner backup tgz");
	}
	$innerEntries = tar_read_entries($innerRaw);
	$rcEntry = find_entry($innerEntries, "etc/rc.local");
	if ($rcEntry === null || $rcEntry["type"] !== "0") {
		throw new OpenAdbException("etc/rc.local not found in backup (unexpected firmware)");
	}
	$rcName = $rcEntry["name"];
	$rcText = $rcEntry["data"];

	if (!preg_match_all("~/sys/[^\\s`\"']*usb_op[^\\s`\"']*~", $rcText, $matches)) {
		throw new OpenAdbException("no usb_op sysfs node found in stock rc.local; inspect this firmware manually");
	}
	$usbPath = $matches[0][0];
	$payload = "echo 1 > " . $usbPath;
	if (str_contains($rcText, $payload)) {
		return [
			"already" => true,
			"payload" => $payload,
		];
	}

	$lines = preg_split("/\r\n|\n|\r/", rtrim($rcText, "\r\n"));
	$inserted = false;
	foreach ($lines as $i => $line) {
		if (trim($line) === "#!/bin/sh") {
			array_splice($lines, $i + 1, 0, [$payload]);
			$inserted = true;
			break;
		}
	}
	if (!$inserted) {
		array_unshift($lines, $payload);
	}
	$newRc = implode("\n", $lines) . "\n";

	$newInnerRaw = tar_build_entries($innerEntries, [$rcName => $newRc]);
	$newInnerGz = gzencode($newInnerRaw, 6);
	if ($newInnerGz === false) {
		throw new OpenAdbException("failed to gzip patched inner backup");
	}
	$newMd5 = md5($newInnerGz) . "\n";
	$newOuterRaw = tar_build_entries($outerEntries, [
		$innerName => $newInnerGz,
		$md5Name => $newMd5,
	]);
	$newOuterGz = gzencode($newOuterRaw, 6);
	if ($newOuterGz === false) {
		throw new OpenAdbException("failed to gzip patched outer backup");
	}
	$newEncrypted = encrypt_backup($newOuterGz, $password);
	return [
		"already" => false,
		"original" => $encryptedBackup,
		"patched" => $newEncrypted,
		"payload" => $payload,
		"innerGz" => $innerGz,
		"newInnerGz" => $newInnerGz,
	];
}

/***********************
 *    Functions End    *
 ***********************/

/********************
 *    Main Logic    *
 ********************/

if (PHP_SAPI === "cli") {
	foreach (array_slice($argv, 1) as $arg) {
		if ($arg === "--help" || $arg === "-h") {
			usage();
			exit(0);
		} elseif (str_starts_with($arg, "--gateway=")) {
			$Gateway = substr($arg, strlen("--gateway="));
		} elseif (str_starts_with($arg, "--password=")) {
			$Password = substr($arg, strlen("--password="));
		} elseif (str_starts_with($arg, "--suffix=")) {
			$Suffix = substr($arg, strlen("--suffix="));
		} else {
			logf("Unknown argument: $arg", "r", "!", "e");
			usage();
			exit(2);
		}
	}
}

if ($Password === "") {
	logf("Web admin password is empty. Fill \$Password or pass --password.", "r", "!", "e");
	exit(2);
}

$cookieFile = tempnam(sys_get_temp_dir(), "openadb_cookie_");
if ($cookieFile === false) {
	logf("Cannot create cookie file in temp dir", "r", "!", "e");
	exit(1);
}
register_shutdown_function(function () use ($cookieFile) {
	@unlink($cookieFile);
});

try {
	$http = new OpenAdbHttp($Gateway, $cookieFile);
	logf("Logging in to " . (str_contains($Gateway, "://") ? rtrim($Gateway, "/") : "http://" . rtrim($Gateway, "/")) . " ...");
	$http->login($Password);
	logf("Logged in as administrator.", "g");

	$infoResp = $http->call("zwrt_web", "device_info");
	$info = $infoResp[0]["result"][1] ?? null;
	if (!is_array($info) || empty($info["imei"])) {
		throw new OpenAdbException("cannot read device_info / IMEI");
	}
	$imei = (string)$info["imei"];
	$version = (string)($info["wa_inner_version"] ?? "unknown");
	$masked = substr($imei, 0, 6) . str_repeat("*", max(0, strlen($imei) - 6));
	logf("Device: MU5250, firmware=$version, IMEI=$masked", "g");

	// ---- Fast path for B27 and older (current boot only) -----------------
	$legacyResp = $http->call("zwrt_bsp.usb", "set", ["mode" => "debug"], null, true);
	$legacyCode = $legacyResp[0]["result"][0] ?? null;
	if ($legacyCode === 0) {
		logf("Legacy zwrt_bsp.usb.set accepted (mode=debug). ADB should be available now.", "g");
		logf("Hint: this legacy path only enables ADB for the current boot.", "y");
		logf("To persist it, after ADB root is available add 'echo 1 > /sys/class/android_usb/android0/usb_op' to /etc/rc.local yourself.", "y");
		exit(0);
	}
	logf("zwrt_bsp.usb.set returned " . json_encode($legacyCode) . "; falling back to config backup/restore.");

	// ---- Backup/restore path for newer firmware -------------------------
	if ($Suffix === "") {
		throw new OpenAdbException("no backup suffix was provided. Pass --suffix=... or set \$Suffix.");
	}

	logf("Requesting fresh config backup ...");
	$backupResp = $http->call("zwrt_mc.device.manager", "device_backup_proc", ["procType" => "web"], null, true);
	$backupCode = $backupResp[0]["result"][0] ?? null;
	if ($backupCode !== 0) {
		throw new OpenAdbException("device_backup_proc failed: " . json_encode($backupResp));
	}

	$encryptedBackup = null;
	sleep(2);
	for ($i = 0; $i < 20; $i++) {
		try {
			$candidate = $http->getBinary("/backup/back_parameter", 60);
			if ($candidate !== "") {
				$encryptedBackup = $candidate;
				break;
			}
		} catch (OpenAdbException $e) {
			if ($i >= 19) {
				throw new OpenAdbException("backup was not downloadable: " . $e->getMessage());
			}
		}
		sleep(1);
	}
	if ($encryptedBackup === null) {
		throw new OpenAdbException("timed out waiting for /backup/back_parameter");
	}
	logf("Backup downloaded: " . strlen($encryptedBackup) . " bytes (kept only in memory).", "g");

	$password = $imei . $Suffix;
	logf("Decrypting backup (des-ede3-cbc / sha256) ...");
	try {
		$patched = build_patched_backup($encryptedBackup, $password);
	} catch (OpenAdbException $e) {
		throw new OpenAdbException($e->getMessage() . " (wrong suffix for this device/firmware?)");
	}
	if (!empty($patched["already"])) {
		logf("rc.local already contains the usb_op payload; device is already unlocked. Nothing to do.", "g");
		exit(0);
	}
	$patchedData = $patched["patched"];
	$sha = hash("sha256", $patchedData);
	logf("Payload inserted into rc.local: " . $patched["payload"], "g");
	logf("Patched backup ready: " . strlen($patchedData) . " bytes, sha256=" . $sha . " (in memory)", "g");

	// Verify the repacked/encrypted backup round-trips and the patched rc.local
	// is valid before touching the device.
	$verifyOuter = decrypt_backup($patchedData, $password);
	$verifyRaw = @gzdecode($verifyOuter);
	if ($verifyRaw === false) {
		throw new OpenAdbException("self-check failed: patched backup cannot be decompressed");
	}
	$verifyEntries = tar_read_entries($verifyRaw);
	$verifyInner = null;
	foreach ($verifyEntries as $entry) {
		if (name_is($entry, "tmp/back_parameter_r1.tgz")) {
			$verifyInner = $entry["data"];
			break;
		}
	}
	if ($verifyInner === null || @gzdecode($verifyInner) === false) {
		throw new OpenAdbException("self-check failed: patched inner tgz invalid");
	}
	logf("Self-check passed: patched backup decrypts and inner tgz is valid.", "g");

	// Re-check identity before write, as in zunlock.py.
	$info2 = $http->call("zwrt_web", "device_info")[0]["result"][1] ?? null;
	if (!is_array($info2) || (string)($info2["imei"] ?? "") !== $imei) {
		throw new OpenAdbException("device identity changed before restore; aborting");
	}

	logf("Uploading patched backup ...");
	$upload = $http->uploadBackup($patchedData);
	if (!isset($upload["sha256sum"]) || !hash_equals($sha, strtolower((string)$upload["sha256sum"]))) {
		throw new OpenAdbException("upload sha256 mismatch; aborting before restore: " . json_encode($upload));
	}
	logf("Uploaded; device sha256 matches local.", "g");

	logf("Triggering restore + reboot ...", "y");
	$restoreResp = $http->call("zwrt_mc.device.manager", "device_restore_proc", ["procType" => "web"], null, true);
	$restoreCode = $restoreResp[0]["result"][0] ?? null;
	if ($restoreCode !== 0) {
		throw new OpenAdbException("device_restore_proc failed: " . json_encode($restoreResp));
	}
	logf("Restore triggered. The device is rebooting and will be offline for about 60-90 seconds.", "g");
	logf("After it comes back, run: adb devices", "g");
	exit(0);
} catch (OpenAdbException $e) {
	logf($e->getMessage(), "r", "!", "e");
	exit(1);
} catch (Throwable $e) {
	logf("Unexpected error: " . $e->getMessage(), "r", "!", "e");
	exit(1);
}
