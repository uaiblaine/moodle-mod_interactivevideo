BEGIN {
    $from = q~        self::validate_context(\context_module::instance((int) $row->cmid, MUST_EXIST));~;
    $to = q~        \context_module::instance((int) $row->cmid, MUST_EXIST);~;
}
s/\Q$from\E/$to/;
