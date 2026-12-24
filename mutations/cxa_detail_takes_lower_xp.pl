# CXA_detail_takes_lower_xp: A non-replacing lower save writes the lower XP into the detail.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~!$replace && $markdone && $wascompleted~;
    $to = q~false && !$replace && $markdone && $wascompleted~;
}
s/\Q$from\E/$to/;
