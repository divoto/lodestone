<?php

namespace Divoto\Lodestone\Index;

use RuntimeException;

/** The built file failed its checks and must not be used. */
final class BrokenBuild extends RuntimeException {}
