<?php
/**
 * Interface WordPress\SMTP\Alerts\Recovery_Channel
 *
 * @package smtp
 */

namespace WordPress\SMTP\Alerts;

/**
 * Contract for a channel that can also tell that sending works again.
 *
 * It adds no methods: `send()` also receives alerts of the type `Alert::TYPE_RECOVERY`, which have
 * no error, recipients or subject. A channel that only implements `Alert_Channel` never gets them,
 * so it can not show a recovery as a failure.
 *
 * @since 1.4.0
 */
interface Recovery_Channel extends Alert_Channel {}
