BEGIN {
    $from = q~['cutoff' => recorder::now() - recorder::retention_days() * DAYSECS]~;
    $to = q~['cutoff' => recorder::now() - 10 * recorder::retention_days() * DAYSECS]~;
}
s/\Q$from\E/$to/;
