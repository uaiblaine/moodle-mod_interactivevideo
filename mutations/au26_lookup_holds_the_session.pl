# AU26_LOOKUP_HOLDS_THE_SESSION: the lookup holds the author's session.
BEGIN {
    $from = q~\core\session\manager::write_close();
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
