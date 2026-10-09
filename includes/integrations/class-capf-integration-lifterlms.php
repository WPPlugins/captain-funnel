<?php
/**
 * LifterLMS integration.
 *
 * @package captain-funnel
 * @license     GPL-2.0-or-later https://www.gnu.org/licenses/gpl-2.0.html
 * @copyright   Copyright (C) 2024 devangvachheta
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAPF_Integration_LifterLMS
 */
class CAPF_Integration_LifterLMS extends CAPF_Integration_Base {

	/**
	 * {@inheritDoc}
	 */
	public function get_slug(): string {
		return 'lifterlms';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_label(): string {
		return 'LifterLMS';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_category(): string {
		return 'LMS';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_plugin_file(): string {
		return 'lifterlms/lifterlms.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function get_triggers(): array {
		$vars = array(
			'{student_name}'    => __( 'Student display name', 'captain-funnel' ),
			'{student_email}'   => __( 'Student email', 'captain-funnel' ),
			'{student_phone}'   => __( 'Student phone (LifterLMS phone field)', 'captain-funnel' ),
			'{course_name}'     => __( 'Course title', 'captain-funnel' ),
			'{lesson_name}'     => __( 'Lesson title', 'captain-funnel' ),
			'{completion_date}' => __( 'Completion date', 'captain-funnel' ),
			'{certificate_url}' => __( 'Certificate URL if available', 'captain-funnel' ),
			'{site_name}'       => __( 'Website name', 'captain-funnel' ),
		);

		return array(
			'llms_course_enrolled'  => array(
				'label'       => __( 'Course Enrolled', 'captain-funnel' ),
				'description' => __( 'Fires when student enrolls in a LifterLMS course.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'llms_course_completed' => array(
				'label'       => __( 'Course Completed', 'captain-funnel' ),
				'description' => __( 'Fires when student completes a LifterLMS course.', 'captain-funnel' ),
				'variables'   => $vars,
			),
			'llms_lesson_completed' => array(
				'label'       => __( 'Lesson Completed', 'captain-funnel' ),
				'description' => __( 'Fires when student completes a LifterLMS lesson.', 'captain-funnel' ),
				'variables'   => $vars,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_action( 'llms_user_enrolled_in_course', array( $this, 'on_enrolled' ), 10, 2 );
		add_action( 'lifterlms_course_completed', array( $this, 'on_course_completed' ), 10, 2 );
		add_action( 'lifterlms_lesson_completed', array( $this, 'on_lesson_completed' ), 10, 2 );
	}

	/**
	 * Handle the enrolled event.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 */
	public function on_enrolled( int $user_id, int $course_id ): void {
		$vars  = $this->build_base( $user_id, $course_id );
		$phone = $vars['{student_phone}'];
		if ( ! empty( $phone ) ) {
			$this->fire_trigger( 'llms_course_enrolled', $phone, $vars, $user_id );
		}
	}

	/**
	 * Handle the course completed event.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 */
	public function on_course_completed( int $user_id, int $course_id ): void {
		$vars                      = $this->build_base( $user_id, $course_id );
		$vars['{completion_date}'] = wp_date( get_option( 'date_format' ) );
		$phone                     = $vars['{student_phone}'];
		if ( ! empty( $phone ) ) {
			$this->fire_trigger( 'llms_course_completed', $phone, $vars, $user_id );
		}
	}

	/**
	 * Handle the lesson completed event.
	 *
	 * @param int $user_id   User ID.
	 * @param int $lesson_id Lesson ID.
	 */
	public function on_lesson_completed( int $user_id, int $lesson_id ): void {
		$course_id             = llms_get_post( $lesson_id ) ? llms_get_post( $lesson_id )->get( 'parent_course' ) : 0;
		$vars                  = $this->build_base( $user_id, (int) $course_id );
		$vars['{lesson_name}'] = get_the_title( $lesson_id );
		$phone                 = $vars['{student_phone}'];
		if ( ! empty( $phone ) ) {
			$this->fire_trigger( 'llms_lesson_completed', $phone, $vars, $user_id );
		}
	}

	/**
	 * Build the variables shared by every trigger.
	 *
	 * @param int $user_id   User ID.
	 * @param int $course_id Course ID.
	 * @return array
	 */
	private function build_base( int $user_id, int $course_id ): array {
		$user  = get_user_by( 'id', $user_id );
		$phone = preg_replace( '/[^0-9]/', '', get_user_meta( $user_id, 'llms_phone', true ) );
		return array(
			'{student_name}'    => $user ? $user->display_name : '',
			'{student_email}'   => $user ? $user->user_email : '',
			'{student_phone}'   => $phone,
			'{course_name}'     => get_the_title( $course_id ),
			'{lesson_name}'     => '',
			'{completion_date}' => '',
			'{certificate_url}' => '',
		);
	}
}
