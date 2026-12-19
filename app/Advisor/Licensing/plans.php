<?php
/**
 * BuddyBot plan configuration. Data only.
 *
 * No numeric usage caps live here: every plan runs on the user's own AI key and plans differ by features only
 * (owner decision F-01, 2026-12-20; WordPress.org Guideline 5). Keys are stable API; do not rename without a
 * migration (SRS 11 LIC-080). Version 2 removed the `limits` and `bounds` blocks. Plans are matched to the
 * Freemius plan by slug/name (free, plus, pro, agency); no Freemius plan IDs live in code (D-088). Labels are translated in Entitlements::plan_label(). Billing lives in Freemius;
 * `display` is display only. Premium features are gated by the feature flags and the capability registry.
 *
 * @package BuddyBot\Advisor
 */

defined( 'ABSPATH' ) || exit;

return array(
	'version' => 2,
	'order'   => array( 'free', 'plus', 'pro', 'agency' ),
	'plans'   => array(
		'free'   => array(
			'label'    => 'free',
			'rank'     => 0,
			'display'  => array(
				'price_usd_year' => 0,
				'sites'          => 1,
			),
			'features' => array(
				'detector.striking_distance' => true,
				'detector.ctr_gap'           => true,
				'detector.zero_click'        => true,
				'detector.new_query_cluster' => true,
				'detector.orphan_thin'       => true,
				'detector.search_gap'        => true,
				'detector.download_demand'   => true,
				'detector.content_decay'     => false,
				'detector.cannibalisation'   => false,
				'detector.yoy'               => false,
				'impact_estimates'           => 'basic',
				'multi_provider'             => false,
				'webhook_notifications'      => false,
				'refine_panel'               => false,
				'image_generation'           => false,
				'white_label'                => false,
				'client_reports'             => false,
			),
		),
		'plus'   => array(
			'label'    => 'plus',
			'rank'     => 1,
			'display'  => array(
				'price_usd_year' => 49,
				'sites'          => 1,
			),
			'features' => array(
				'detector.striking_distance' => true,
				'detector.ctr_gap'           => true,
				'detector.zero_click'        => true,
				'detector.new_query_cluster' => true,
				'detector.orphan_thin'       => true,
				'detector.search_gap'        => true,
				'detector.download_demand'   => true,
				'detector.content_decay'     => true,
				'detector.cannibalisation'   => false,
				'detector.yoy'               => false,
				'impact_estimates'           => 'full',
				'multi_provider'             => false,
				'webhook_notifications'      => false,
				'refine_panel'               => false,
				'image_generation'           => false,
				'white_label'                => false,
				'client_reports'             => false,
			),
		),
		'pro'    => array(
			'label'    => 'pro',
			'rank'     => 2,
			'display'  => array(
				'price_usd_year' => 99,
				'sites'          => 5,
			),
			'features' => array(
				'detector.striking_distance' => true,
				'detector.ctr_gap'           => true,
				'detector.zero_click'        => true,
				'detector.new_query_cluster' => true,
				'detector.orphan_thin'       => true,
				'detector.search_gap'        => true,
				'detector.download_demand'   => true,
				'detector.content_decay'     => true,
				'detector.cannibalisation'   => true,
				'detector.yoy'               => true,
				'impact_estimates'           => 'full',
				'multi_provider'             => true,
				'webhook_notifications'      => true,
				'refine_panel'               => true,
				'image_generation'           => true,
				'white_label'                => false,
				'client_reports'             => false,
			),
		),
		'agency' => array(
			'label'    => 'agency',
			'rank'     => 3,
			'display'  => array(
				'price_usd_year' => 249,
				'sites'          => 25,
			),
			'features' => array(
				'detector.striking_distance' => true,
				'detector.ctr_gap'           => true,
				'detector.zero_click'        => true,
				'detector.new_query_cluster' => true,
				'detector.orphan_thin'       => true,
				'detector.search_gap'        => true,
				'detector.download_demand'   => true,
				'detector.content_decay'     => true,
				'detector.cannibalisation'   => true,
				'detector.yoy'               => true,
				'impact_estimates'           => 'full',
				'multi_provider'             => true,
				'webhook_notifications'      => true,
				'refine_panel'               => true,
				'image_generation'           => true,
				'white_label'                => true,
				'client_reports'             => true,
			),
		),
	),
);
