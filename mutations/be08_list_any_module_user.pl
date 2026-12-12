# be08_list_any_module_user: List the library for anybody the companion admits in an activity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            require_login($cm->course, false, $cm);
            coursestaff::require_staff($context, 'mod/interactivevideo:edit');~;
    $to = q~            require_login($cm->course, false, $cm);~;
}
s/\Q$from\E/$to/;
