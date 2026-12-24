# AU86_CHAPTER_REMEMBERS_AN_OLD_WAY: A chapter reached by itself goes the way another chapter once led to it.
BEGIN {
    $from = q~ && this.led.from == state.currentanno?.id~;
    $to = q~~;
}
s/\Q$from\E/$to/;
