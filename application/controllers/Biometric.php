<?php

if (!defined('BASEPATH')) {
	exit('No direct script access allowed');
}

class Biometric extends MY_Controller
{

	public function __construct()
	{
		parent::__construct();

		$this->load->helper('json_output');
		$this->load->library('mailsmsconf');
		// staffattendancemodel is used below, so load it explicitly
		$this->load->model(['setting_model', 'student_model', 'stuattendence_model', 'staffattendancemodel', 'studentAttendaceSetting_model', 'staffAttendaceSetting_model']);
	}

	/**
	 * Receives one punch per POST.
	 * 200 = stored (or already stored). Any other status makes AdvAttend retry
	 * and keeps the punch visible in its Outbox.
	 */
	public function index()
	{
		if ($this->input->server('REQUEST_METHOD') != 'POST') {
			return $this->reply(400, 'Bad request.');
		}

		// Shared key: set $config['biometric_key'], and put the same value in AdvAttend's Token field
		$key = (string) $this->config->item('biometric_key');
		if ($key !== '' && !hash_equals($key, $this->sentKey())) {
			return $this->reply(401, 'Invalid key');
		}

		$raw    = file_get_contents('php://input');
		$params = json_decode($raw, true);
		if (!is_array($params)) {
			return $this->reply(400, 'No Parameter Found');
		}

		foreach (array('user_id', 't', 'serial_number') as $field) {
			if (empty($params[$field]) || !is_scalar($params[$field])) {
				return $this->reply(400, 'Missing field: ' . $field);
			}
		}

		$user_id = trim((string) $params['user_id']);
		$serial  = trim((string) $params['serial_number']);
		$time    = strtotime((string) $params['t']);

		// No quotes or backslashes: guards the lookup query
		if (!preg_match('#^[A-Za-z0-9 ._/\-]{1,60}$#D', $user_id)) {
			return $this->reply(400, 'Invalid user_id');
		}
		if ($time === false) {
			return $this->reply(400, 'Invalid time');
		}

		$settings = $this->setting_model->getSchoolDetail();
		if (!$settings->biometric) {
			return $this->reply(403, 'Biometric is disabled');
		}

		$devices = array_map('trim', explode(',', (string) $settings->biometric_device));
		if (!in_array($serial, $devices, true)) {
			return $this->reply(403, 'Device not registered: ' . $serial);
		}

		$person = $this->student_model->biometric_attendance($user_id);
		if (!$person) {
			return $this->reply(404, 'No student or staff found for: ' . $user_id);
		}

		$record = array(
			'date'                  => date('Y-m-d', $time),
			'biometric_attendence'  => 1,
			'remark'                => '',
			'created_at'            => date('Y-m-d H:i:s', $time),
			'biometric_device_data' => $raw,
		);

		if ($person->table_type == 'staff') {
			$record['staff_id']                 = $person->id;
			$record['staff_attendance_type_id'] = '';
			$result = $this->staffattendancemodel->onlineattendence($record);
		} else {
			$record['student_session_id'] = $person->id;
			$record['attendence_type_id'] = '';
			$result = $this->stuattendence_model->onlineattendence($record, $person->class_section_id);
		}

		if ($result == 1) {
			return $this->reply(200, 'Attendance submitted');
		}
		if ($result == 2) {
			return $this->reply(422, 'Attendance setting not configured, or contact to admin');
		}
		return $this->reply(200, 'Attendance already submitted');
	}

	private function sentKey()
	{
		// AdvAttend sends its Token as X-AdvAttend-Token; ?key= also works
		$token = (string) $this->input->server('HTTP_X_ADVATTEND_TOKEN');
		return $token !== '' ? $token : (string) $this->input->get('key');
	}

	private function reply($status, $message)
	{
		json_output($status, array('status' => $status, 'message' => $message));
	}
}