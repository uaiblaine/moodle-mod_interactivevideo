# S503_any_type_asked.
BEGIN {
    $from = q~        $source = registry::sources()[$activity->type] ?? null;~;
    $to = q~        $source = array_values(registry::sources())[0] ?? null;~;
}
s/\Q$from\E/$to/;
