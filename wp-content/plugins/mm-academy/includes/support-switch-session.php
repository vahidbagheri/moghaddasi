<?php
/** In-memory WC session for support only; no real cart/session rows touched. */
defined('ABSPATH') || exit;
class MM_Academy_Support_Session extends WC_Session_Handler {
    public function init() { $this->_customer_id=(string)get_current_user_id(); $this->_data=array(); }
    public function has_session() { return true; }
    public function get_session_cookie() { return false; }
    public function set_customer_session_cookie($set) {}
    public function save_data($old_session_key='') {}
    public function get_session($customer_id,$default_value=false) { return $default_value; }
    public function get_session_data_from_storage(): array { return array(); }
    public function delete_session($customer_id) {}
    public function update_session_timestamp($customer_id,$timestamp) {}
    public function destroy_session() { $this->_data=array(); }
    public function forget_session() { $this->_data=array(); }
}
