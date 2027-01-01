# RFA_identity_field_granted: A native identity field is shown whatever showuseridentity and viewuseridentity say.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~                $allowed = in_array($field, $identity, true);~;
    $to0 = q~                $allowed = true;~;
}
s/\Q$from0\E/$to0/;
