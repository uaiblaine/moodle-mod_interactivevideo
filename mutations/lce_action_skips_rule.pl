# LCE_action_skips_rule: ajax.php's own-clear action no longer applies the rule.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~interactivevideo_util::require_own_clear_allowed($item, $cm, (int) $rec->userid);~;
    $to = q~// Rule removed.~;
}
s/\Q$from\E/$to/;
