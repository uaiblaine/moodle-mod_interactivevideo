# ECS_STREAM_TIMEOUT_UNCAPPED: a stream read near the deadline keeps the runner's whole timeout.
BEGIN {
    $from = q~                    $runner = $left < $this->probe->get_timeout() ? $this->probe->with_timeout((float) $left) : $this->probe;~;
    $to = q~                    $runner = $this->probe;~;
}
s/\Q$from\E/$to/;
