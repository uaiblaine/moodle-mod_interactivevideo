# AU29_SECRET_ENCRYPTED_TWICE: the upgrade encrypts an encrypted secret again.
BEGIN {
    $from = q~if ($stored !== '' && !self::is_encrypted($stored)) {~;
    $to = q~if ($stored !== '') {~;
}
s/\Q$from\E/$to/;
