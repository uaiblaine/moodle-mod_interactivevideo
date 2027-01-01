# SL_course_files_capability_only: the course defaults' files ask the capabilities alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff(
            $context,
            ['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance']
        );~;
    $to = q~        if (!has_any_capability(['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance'], $context)) {
            throw new required_capability_exception($context, 'mod/interactivevideo:manage', 'nopermissions', '');
        }~;
}
s/\Q$from\E/$to/;
