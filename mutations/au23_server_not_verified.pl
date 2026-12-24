# AU23_SERVER_NOT_VERIFIED: a request accepts any certificate.
BEGIN {
    $from = q~'CURLOPT_SSL_VERIFYPEER' => true~;
    $to = q~'CURLOPT_SSL_VERIFYPEER' => 0~;
}
s/\Q$from\E/$to/;
