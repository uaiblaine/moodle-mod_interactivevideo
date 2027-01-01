# OXJ_IFRAME_PREVIEW_PADDING_UNCHECKED: Print the posted padding into the edit form's preview without checking it.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$char1 = self::clean_padding($forminstance->optional_param('char1', 0, PARAM_TEXT));~;
    $to = q~$char1 = $forminstance->optional_param('char1', 0, PARAM_TEXT);~;
}
s/\Q$from\E/$to/;
