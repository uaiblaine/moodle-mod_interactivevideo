# CXB_uncompleted_detail_floors: A detail beside an id the learner had not completed keeps its XP.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$wascompleted && $livexp~;
    $to = q~$livexp~;
}
s/\Q$from\E/$to/;
