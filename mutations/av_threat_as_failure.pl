# AV_THREAT_AS_FAILURE: a threat is read as a failed scan.
BEGIN {
    $from = q~            if (self::is_threat($e)) {~;
    $to = q~            if (false) {~;
}
s/\Q$from\E/$to/;
