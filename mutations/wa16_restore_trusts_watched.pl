BEGIN {
    $from = q~            'watched' => $ranges::length($union),~;
    $to = q~            'watched' => (float) $data->watched,~;
}
s/\Q$from\E/$to/;
