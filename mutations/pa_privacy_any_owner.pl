# PA_privacy_any_owner: erasing one teacher deletes every export in the context.
BEGIN {
    $from = q~AND filename <> '.' AND userid $insql",~;
    $to = q~AND filename <> '.' AND (userid $insql OR userid IS NOT NULL)",~;
}
s/\Q$from\E/$to/;
