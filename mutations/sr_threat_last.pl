# SR_THREAT_LAST: on the last scan a threat is reported as a failed scan.
BEGIN {
    $from = q~            if (self::is_threat($e)) {~;
    $to = q~            if (!$lastattempt && self::is_threat($e)) {~;
}
s/\Q$from\E/$to/;
