# S404_destination_not_offered.
BEGIN {
    $from = q~$source = registry::offered($context)[$type] ?? null;~;
    $to = q~$source = registry::sources()[$type] ?? null;~;
}
s/\Q$from\E/$to/;
