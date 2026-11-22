# ECD_TRACKS_UNCAPPED: every caption stream is read, past MAX_TRACKS.
BEGIN {
    $from = q~            if (count($kept) >= self::MAX_TRACKS) {
                break;
            }
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
