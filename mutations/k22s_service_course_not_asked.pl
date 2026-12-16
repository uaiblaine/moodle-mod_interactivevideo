# K22S_service_course_not_asked: start_upload asks the capability alone, not the staff way in.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        coursestaff::require_staff($context, 'mod/interactivevideo:addinstance');
        return $context;~;
    $to = q~        require_capability('mod/interactivevideo:addinstance', $context);
        return $context;~;
}
s/\Q$from\E/$to/;
