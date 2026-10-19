# RPE_picture_columns_kept: The user table's picture and contextid columns stay on the row.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        unset($user->picture, $user->contextid);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
