# GIB_repair_overwrites_stored_xp: a log repair writes the details' sum over the stored XP.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            $record->xp = max(
                (float) ($record->xp ?? 0),~;
    $to = q~            $record->xp = max(
                0.0,~;
}
s/\Q$from\E/$to/;
