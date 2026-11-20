# PT_SAME_TIMEOUT: the retry after a timeout gets no more time than the first try.
BEGIN {
    $from = q~            return $this->probe->with_timeout($this->probe->get_timeout() * self::TIMEOUT_RETRY_FACTOR)->probe($path);~;
    $to = q~            return $this->probe->with_timeout($this->probe->get_timeout())->probe($path);~;
}
s/\Q$from\E/$to/;
