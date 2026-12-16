# S317_location_declared_twice.
BEGIN {
    $from = q~if (!\mod_interactivevideo\local\bunnystream::handed_over()) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
