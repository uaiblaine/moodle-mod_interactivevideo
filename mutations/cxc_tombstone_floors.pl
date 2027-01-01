# CXC_tombstone_floors: A tombstone's XP floors a new completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (empty($entry->deleted)) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
