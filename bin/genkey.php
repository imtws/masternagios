<?php
/**
 * 비밀번호 암호화 키 생성.
 *
 *   php bin/genkey.php [키 파일 경로]   (기본: config의 secret_key_file, /etc/masternagios/secret.key)
 *
 * 이미 키 파일이 있으면 덮어쓰지 않는다. 키를 바꾸면 저장된 비밀번호를 모두 다시 입력해야 한다.
 * 생성 후 소유자를 웹 프로세스 계정으로 바꾼다: chown apache:apache <파일>
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/bootstrap.php';

$path = $argv[1] ?? (string)AppConfig::get('secret_key_file');

if (file_exists($path)) {
    fwrite(STDERR, "키 파일이 이미 있습니다: {$path}\n덮어쓰지 않습니다. 바꾸려면 직접 지운 뒤 다시 실행하세요.\n");
    exit(1);
}

$dir = dirname($path);
if (!is_dir($dir) && !mkdir($dir, 0750, true)) {
    fwrite(STDERR, "디렉터리를 만들 수 없습니다: {$dir}\n");
    exit(1);
}

$old = umask(0077);
$fh = fopen($path, 'x');
umask($old);
if ($fh === false) {
    fwrite(STDERR, "키 파일을 만들 수 없습니다: {$path}\n");
    exit(1);
}
fwrite($fh, SecretBox::generateKey() . "\n");
fclose($fh);
chmod($path, 0600);

echo "키 파일을 만들었습니다: {$path} (권한 600)\n";
echo "다음 명령으로 웹 프로세스 계정에 소유권을 넘기세요:\n  chown apache:apache {$path} && chown root:apache {$dir} && chmod 750 {$dir}\n";
