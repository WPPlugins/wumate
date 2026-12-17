<?php
if ( ! defined( 'ABSPATH' ) ) exit;
class WUMATE_Feature_BOGO extends WUMATE_Feature_Base {
	protected function frontend_class(): string {
		return 'WUMATE_BOGO'; // the default would be WUMATE_B_O_G_O
	}
}
