# OXH_FLEXBOOK_SAVE_UNCHECKED: The flexbook iframe form saves the posted padding unchecked (its test skips where mod_flexbook is absent).
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $data->char1 = helper::clean_padding($data->char1 ?? '');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
