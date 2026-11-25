<?php

namespace teamones\breaker;

/** Host HTTP handlers may map this to 503; it is not a local liveness signal. */
final class DownstreamUnavailable extends \RuntimeException {}
