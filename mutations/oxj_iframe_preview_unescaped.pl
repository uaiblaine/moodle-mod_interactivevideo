# OXJ_IFRAME_PREVIEW_UNESCAPED: Print the posted padding into the edit form's preview unescaped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~s($forminstance->optional_param('char1', 0, PARAM_TEXT))~;
    $to = q~$forminstance->optional_param('char1', 0, PARAM_TEXT)~;
}
s/\Q$from\E/$to/;
