# RPD_initials_fixed_order: The initials ignore the name format.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$fields = order_in_string(\core_user\fields::get_name_fields(), \core_user::get_dummy_fullname());~;
    $to = q~$fields = ['firstname', 'lastname'];~;
}
s/\Q$from\E/$to/;
