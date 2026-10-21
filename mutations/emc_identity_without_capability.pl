# EMC_identity_without_capability: An identity field counts whether or not the viewer may see identity fields.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~\core_user\fields::get_identity_fields($context, false)~;
    $to0 = q~\core_user\fields::get_identity_fields(null, false)~;
}
s/\Q$from0\E/$to0/;
