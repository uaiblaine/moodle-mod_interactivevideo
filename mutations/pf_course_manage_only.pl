# pf_course_manage_only: The course defaults are served to the manage capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~['mod/interactivevideo:manage', 'mod/interactivevideo:addinstance']~;
    $to = q~['mod/interactivevideo:manage']~;
}
s/\Q$from\E/$to/;
