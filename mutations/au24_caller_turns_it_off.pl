# AU24_CALLER_TURNS_IT_OFF: a caller's options can turn verification off.
BEGIN {
    $from = q~return ['CURLOPT_SSL_VERIFYPEER' => true, 'CURLOPT_SSL_VERIFYHOST' => 2] + $options;~;
    $to = q~return $options + ['CURLOPT_SSL_VERIFYPEER' => true, 'CURLOPT_SSL_VERIFYHOST' => 2];~;
}
s/\Q$from\E/$to/;
