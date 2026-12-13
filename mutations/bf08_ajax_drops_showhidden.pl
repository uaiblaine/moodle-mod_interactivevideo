# bf08_ajax_drops_showhidden: Drop the picker's switch in the ajax action.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            (bool) optional_param('showhidden', false, PARAM_BOOL)~;
    $to = q~            false~;
}
s/\Q$from\E/$to/;
