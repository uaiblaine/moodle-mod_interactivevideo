# PGB_ws_raw_group: The page service filters on the posted group unchecked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~$groupid = \interactivevideo_util::resolve_report_group($cm, $context, $params['groupid']);~;
    $to0 = q~$groupid = $params['groupid'];~;
}
s/\Q$from0\E/$to0/;
