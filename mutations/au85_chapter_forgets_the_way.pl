# AU85_CHAPTER_FORGETS_THE_WAY: A chapter another chapter led to goes the way the player says.
BEGIN {
    $from = q~const direction = led ? this.led.direction : state.direction;~;
    $to = q~const direction = state.direction;~;
}
s/\Q$from\E/$to/;
