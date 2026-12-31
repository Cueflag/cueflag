<?php
// ACF's field type base class, as far as Integrations\AcfVideoField uses it.
if ( ! class_exists( 'acf_field' ) ) {
	class acf_field {
		public $name        = '';
		public $label       = '';
		public $category    = 'basic';
		public $description = '';
		public $supports    = array( 'escaping_html' => false, 'required' => true );
		public function __construct() { $this->initialize(); }
		public function initialize() {}
	}
}
