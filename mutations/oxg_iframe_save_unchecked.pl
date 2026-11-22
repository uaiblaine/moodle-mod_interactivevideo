# OXG_IFRAME_SAVE_UNCHECKED: The iframe form saves the posted padding unchecked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $data->char1 = helper::clean_padding($data->char1 ?? '');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
