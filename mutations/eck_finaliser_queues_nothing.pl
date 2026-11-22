# ECK_FINALISER_QUEUES_NOTHING: a ready upload leaves its captions to the first view.
BEGIN {
    $from = q~                $this->queue_captions($contenthash);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
