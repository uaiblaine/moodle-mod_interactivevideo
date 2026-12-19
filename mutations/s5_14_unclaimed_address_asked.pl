# S514_unclaimed_address_asked.
BEGIN {
    $from = q~ || !registry::claims($source, $activity->videourl)~;
    $to = q~~;
}
s/\Q$from\E/$to/;
