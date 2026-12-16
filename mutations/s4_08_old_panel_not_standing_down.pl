# S408_old_panel_not_standing_down.
BEGIN {
    $from = q~&& !videosource\upload::handed_over(self::SOURCE);~;
    $to = q~&& true;~;
}
s/\Q$from\E/$to/;
