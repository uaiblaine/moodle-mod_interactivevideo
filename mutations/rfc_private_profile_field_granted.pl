# RFC_private_profile_field_granted: A private or hidden custom profile field is shown without viewalldetails.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~                return has_capability('moodle/user:viewalldetails', $coursecontext);~;
    $to0 = q~                return true;~;
}
s/\Q$from0\E/$to0/;
