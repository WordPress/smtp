<?php
/**
 * Alert channel used by the tests, which also accepts recovery alerts.
 *
 * @package smtp
 */

namespace WordPress\SMTP\Test_Utils\Alerts;

use WordPress\SMTP\Alerts\Recovery_Channel;

/**
 * Records the alerts it receives, recovery alerts included.
 */
class Fake_Recovery_Channel extends Fake_Channel implements Recovery_Channel {}
