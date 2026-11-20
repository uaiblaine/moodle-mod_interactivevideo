# RFD_teachers_profile_field_granted: A profile field visible to teachers is shown without viewuseridentity.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~                return has_capability('moodle/site:viewuseridentity', $coursecontext);~;
    $to0 = q~                return true;~;
}
s/\Q$from0\E/$to0/;
