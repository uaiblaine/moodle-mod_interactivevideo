# ECB_LISTING_UNCAPPED: the stream listing gets the packets' output cap.
BEGIN {
    $from = q~        return $this->stream === null ? self::MAX_LIST_OUTPUT : static::MAX_OUTPUT;~;
    $to = q~        return static::MAX_OUTPUT;~;
}
s/\Q$from\E/$to/;
