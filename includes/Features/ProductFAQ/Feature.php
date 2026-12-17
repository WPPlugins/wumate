<?php
if ( ! defined( 'ABSPATH' ) ) exit;
class WUMATE_Feature_ProductFAQ extends WUMATE_Feature_Base {
	public function title(): string {
		return 'Product FAQ';
	}
	protected function frontend_class(): string {
		return 'WUMATE_Product_FAQ'; // default naming would give WUMATE_Product_F_A_Q
	}
}
