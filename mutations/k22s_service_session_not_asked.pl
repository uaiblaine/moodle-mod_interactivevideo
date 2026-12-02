# K22S_service_session_not_asked: a service naming a session trusts validate_context(), guest access included.
BEGIN {
    $from = q~        self::validate_context($context);
        self::require_staff_way_in($context);
        require_capability('mod/interactivevideo:addinstance', $context);
        return [$row, $context];~;
    $to = q~        self::validate_context($context);
        require_capability('mod/interactivevideo:addinstance', $context);
        return [$row, $context];~;
}
s/\Q$from\E/$to/;
