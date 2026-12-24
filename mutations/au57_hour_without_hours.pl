# AU57_HOUR_WITHOUT_HOURS: a video of one hour shows no hours.
BEGIN {
    $from = q~$duration >= 3600~;
    $to = q~$duration > 3600~;
}
s/\Q$from\E/$to/;
