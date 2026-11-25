# UF_REASON_NOT_READ: the finalisation does not read the recorded error of a failed version check.
BEGIN {
    $from = q~        return $reason !== '' ? ['reason' => $reason] : [];~;
    $to = q~        return [];~;
}
s/\Q$from\E/$to/;
