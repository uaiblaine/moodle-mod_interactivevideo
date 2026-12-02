# K22S_service_course_not_asked: a service naming a course trusts validate_context(), guest access included.
# The first occurrence is authorise_course().
BEGIN {
    $from = q~        self::validate_context($context);
        self::require_staff_way_in($context);
        require_capability('mod/interactivevideo:addinstance', $context);
        return $context;~;
    $to = q~        self::validate_context($context);
        require_capability('mod/interactivevideo:addinstance', $context);
        return $context;~;
}
s/\Q$from\E/$to/;
