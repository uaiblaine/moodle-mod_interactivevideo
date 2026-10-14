# RF_lastviewed_overwritten: Overwrite the survivor's resume point with a removed row's.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~WHERE id = :id AND (lastviewed IS NULL OR lastviewed = 0)",~;
    $to = q~WHERE id = :id",~;
}
s/\Q$from\E/$to/;
