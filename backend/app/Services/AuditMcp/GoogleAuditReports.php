<?php

namespace App\Services\AuditMcp;

use App\Models\AdAccount;
use App\Services\GoogleAdsClientFactory;
use App\Services\GoogleFetchService;
use Google\ApiCore\ApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Read-only native Google Ads reports. Each query is deliberately independent. */
class GoogleAuditReports
{
    private const METRICS = 'metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions, metrics.conversions_value';

    /** The report names are stable MCP identifiers, independent of GAQL resource names. */
    public static function reports(): array
    {
        $metrics = self::METRICS;
        $pmax = ['PERFORMANCE_MAX'];
        $search = ['SEARCH'];
        $demandGen = ['DEMAND_GEN'];
        $shopping = ['SHOPPING', 'PERFORMANCE_MAX', 'DEMAND_GEN'];

        // Fields with fragile metric compatibility are kept in separate reports.
        return [
            'account_tracking' => self::settings('customer', 'customer.id, customer.descriptive_name, customer.currency_code, customer.time_zone, customer.auto_tagging_enabled, customer.conversion_tracking_setting.conversion_tracking_status, customer.conversion_tracking_setting.cross_account_conversion_tracking_id, customer.conversion_tracking_setting.enhanced_conversions_for_leads_enabled', campaign: false),
            'campaign_settings' => self::settings('campaign', 'campaign.id, campaign.name, campaign.status, campaign.primary_status, campaign.primary_status_reasons, campaign.advertising_channel_type, campaign.advertising_channel_sub_type, campaign.bidding_strategy_type, campaign.bidding_strategy, campaign.campaign_budget, campaign.optimization_score, campaign.start_date_time, campaign.end_date_time, campaign.network_settings.target_google_search, campaign.network_settings.target_search_network, campaign.network_settings.target_content_network, campaign.geo_target_type_setting.positive_geo_target_type'),
            'budgets' => self::settings('campaign', 'campaign.id, campaign_budget.id, campaign_budget.name, campaign_budget.amount_micros, campaign_budget.total_amount_micros, campaign_budget.explicitly_shared, campaign_budget.status, campaign_budget.delivery_method', order: 'campaign.id'),
            'bidding_targets' => self::settings('campaign', 'campaign.id, campaign.bidding_strategy_type, campaign.maximize_conversions.target_cpa_micros, campaign.maximize_conversion_value.target_roas, campaign.target_cpa.target_cpa_micros, campaign.target_roas.target_roas, campaign.target_impression_share.location, campaign.target_impression_share.location_fraction_micros, campaign.bidding_strategy_system_status'),
            'portfolio_bidding' => self::settings('bidding_strategy', 'bidding_strategy.id, bidding_strategy.name, bidding_strategy.status, bidding_strategy.type, bidding_strategy.target_cpa.target_cpa_micros, bidding_strategy.target_roas.target_roas', campaign: false),
            'campaign_performance' => self::performance('campaign', 'campaign.id, campaign.name, campaign.advertising_channel_type', $metrics),
            'campaign_efficiency' => self::performance('campaign', 'campaign.id', 'metrics.ctr, metrics.average_cpc, metrics.average_cpm, metrics.cost_per_conversion, metrics.conversions_from_interactions_rate, metrics.conversions_value_per_cost, metrics.all_conversions, metrics.all_conversions_value, metrics.interactions'),
            'campaign_channels' => self::performance('campaign', 'campaign.id, segments.ad_network_type', $metrics, order: 'campaign.id, segments.ad_network_type'),
            'campaign_device' => self::performance('campaign', 'campaign.id, segments.device', $metrics, order: 'campaign.id, segments.device'),
            'campaign_history' => self::performance('campaign', 'campaign.id, segments.month', $metrics, order: 'campaign.id, segments.month'),
            'campaign_schedule_performance' => self::performance('campaign', 'campaign.id, segments.day_of_week, segments.hour', $metrics, order: 'campaign.id, segments.day_of_week, segments.hour'),
            'search_impression_share' => self::performance('campaign', 'campaign.id', 'metrics.search_impression_share, metrics.search_budget_lost_impression_share, metrics.search_rank_lost_impression_share, metrics.search_top_impression_share, metrics.search_absolute_top_impression_share, metrics.search_budget_lost_top_impression_share, metrics.search_rank_lost_top_impression_share', $search),
            'campaign_criteria' => self::settings('campaign_criterion', 'campaign.id, campaign_criterion.criterion_id, campaign_criterion.type, campaign_criterion.status, campaign_criterion.negative, campaign_criterion.location.geo_target_constant, campaign_criterion.language.language_constant, campaign_criterion.keyword.text, campaign_criterion.keyword.match_type, campaign_criterion.ad_schedule.day_of_week, campaign_criterion.ad_schedule.start_hour, campaign_criterion.ad_schedule.end_hour, campaign_criterion.ad_schedule.start_minute, campaign_criterion.ad_schedule.end_minute, campaign_criterion.user_list.user_list'),
            'campaign_brand_lists' => self::settings('campaign_criterion', 'campaign.id, campaign_criterion.criterion_id, campaign_criterion.negative, campaign_criterion.brand_list.shared_set', conditions: ['campaign_criterion.type = BRAND_LIST']),
            'ad_group_settings' => self::settings('ad_group', 'campaign.id, ad_group.id, ad_group.name, ad_group.status, ad_group.type, ad_group.primary_status, ad_group.primary_status_reasons, ad_group.target_cpa_micros, ad_group.target_roas, ad_group.effective_target_cpa_micros, ad_group.effective_target_roas, ad_group.optimized_targeting_enabled, ad_group.targeting_setting.target_restrictions', adGroup: true),
            'ad_group_criteria' => self::settings('ad_group_criterion', 'campaign.id, ad_group.id, ad_group_criterion.criterion_id, ad_group_criterion.type, ad_group_criterion.status, ad_group_criterion.negative, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type, ad_group_criterion.user_list.user_list, ad_group_criterion.user_interest.user_interest_category, ad_group_criterion.age_range.type, ad_group_criterion.gender.type, ad_group_criterion.placement.url', adGroup: true),
            'ad_group_audiences' => self::settings('ad_group_criterion', 'campaign.id, ad_group.id, ad_group_criterion.criterion_id, ad_group_criterion.negative, ad_group_criterion.audience.audience, ad_group_criterion.custom_audience.custom_audience, ad_group_criterion.combined_audience.combined_audience', adGroup: true),
            'audience_definitions' => self::settings('audience', 'audience.resource_name, audience.id, audience.name, audience.description, audience.status, audience.scope, audience.asset_group, audience.dimensions, audience.exclusion_dimension', campaign: false) + ['audience' => true],
            'custom_audiences' => self::settings('custom_audience', 'custom_audience.id, custom_audience.name, custom_audience.status, custom_audience.type, custom_audience.members', campaign: false),
            'user_lists' => self::settings('user_list', 'user_list.id, user_list.name, user_list.type, user_list.membership_status, user_list.membership_life_span, user_list.size_for_search, user_list.size_for_display, user_list.eligible_for_search, user_list.eligible_for_display', campaign: false),
            'lookalike_lists' => self::settings('user_list', 'user_list.id, user_list.name, user_list.lookalike_user_list.seed_user_list_ids, user_list.lookalike_user_list.expansion_level, user_list.lookalike_user_list.country_codes', $demandGen, campaign: false),
            'ad_group_performance' => self::performance('ad_group', 'campaign.id, ad_group.id', $metrics, adGroup: true),
            'audience_performance' => self::performance('ad_group_audience_view', 'campaign.id, ad_group.id, ad_group_criterion.criterion_id', $metrics, adGroup: true),
            'campaign_audience_performance' => self::performance('campaign_audience_view', 'campaign.id, campaign_criterion.criterion_id', $metrics),
            'age_performance' => self::performance('age_range_view', 'campaign.id, ad_group.id, ad_group_criterion.age_range.type', $metrics, adGroup: true),
            'gender_performance' => self::performance('gender_view', 'campaign.id, ad_group.id, ad_group_criterion.gender.type', $metrics, adGroup: true),
            'geography' => self::performance('geographic_view', 'campaign.id, geographic_view.country_criterion_id, geographic_view.location_type', $metrics, order: 'campaign.id, geographic_view.country_criterion_id, geographic_view.location_type'),
            'landing_pages' => self::performance('landing_page_view', 'campaign.id, landing_page_view.unexpanded_final_url', $metrics, order: 'campaign.id, landing_page_view.unexpanded_final_url'),
            'expanded_landing_pages' => self::performance('expanded_landing_page_view', 'campaign.id, expanded_landing_page_view.expanded_final_url', $metrics, order: 'campaign.id, expanded_landing_page_view.expanded_final_url'),
            'conversion_actions' => self::settings('conversion_action', 'conversion_action.id, conversion_action.name, conversion_action.category, conversion_action.origin, conversion_action.type, conversion_action.status, conversion_action.primary_for_goal, conversion_action.counting_type, conversion_action.include_in_conversions_metric, conversion_action.click_through_lookback_window_days, conversion_action.view_through_lookback_window_days, conversion_action.attribution_model_settings.attribution_model, conversion_action.value_settings.default_value, conversion_action.value_settings.always_use_default_value', campaign: false),
            'account_conversion_goals' => self::settings('customer_conversion_goal', 'customer_conversion_goal.category, customer_conversion_goal.origin, customer_conversion_goal.biddable', campaign: false),
            'campaign_conversion_goals' => self::settings('campaign_conversion_goal', 'campaign_conversion_goal.campaign, campaign_conversion_goal.category, campaign_conversion_goal.origin, campaign_conversion_goal.biddable', campaign: false),
            'conversion_goal_overrides' => self::settings('conversion_goal_campaign_config', 'conversion_goal_campaign_config.campaign, conversion_goal_campaign_config.goal_config_level, conversion_goal_campaign_config.custom_conversion_goal', campaign: false),
            'custom_conversion_goals' => self::settings('custom_conversion_goal', 'custom_conversion_goal.id, custom_conversion_goal.name, custom_conversion_goal.status, custom_conversion_goal.conversion_actions', campaign: false),
            'conversion_performance' => self::performance('campaign', 'campaign.id, segments.conversion_action, segments.conversion_action_name, segments.conversion_action_category', 'metrics.conversions, metrics.conversions_value, metrics.all_conversions, metrics.all_conversions_value, metrics.view_through_conversions', order: 'campaign.id, segments.conversion_action'),
            'conversion_lag' => self::performance('campaign', 'campaign.id, segments.conversion_lag_bucket', 'metrics.conversions, metrics.conversions_value, metrics.all_conversions', order: 'campaign.id, segments.conversion_lag_bucket'),
            'conversion_attribution_events' => self::performance('campaign', 'campaign.id, segments.conversion_attribution_event_type', 'metrics.conversions, metrics.conversions_value, metrics.all_conversions', order: 'campaign.id, segments.conversion_attribution_event_type'),
            'conversion_by_date' => self::performance('campaign', 'campaign.id, segments.date', 'metrics.conversions_by_conversion_date, metrics.conversions_value_by_conversion_date, metrics.all_conversions_by_conversion_date', order: 'campaign.id, segments.date'),
            'change_history' => self::settings('change_event', 'change_event.change_date_time, change_event.change_resource_type, change_event.resource_change_operation, change_event.changed_fields, change_event.campaign, change_event.ad_group', campaign: false, order: 'change_event.change_date_time DESC'),
            'ads' => self::settings('ad_group_ad', 'campaign.id, ad_group.id, ad_group_ad.ad.id, ad_group_ad.ad.name, ad_group_ad.ad.type, ad_group_ad.status, ad_group_ad.ad_strength, ad_group_ad.primary_status, ad_group_ad.primary_status_reasons, ad_group_ad.policy_summary.approval_status, ad_group_ad.ad.final_urls', adGroup: true),
            'ad_performance' => self::performance('ad_group_ad', 'campaign.id, ad_group.id, ad_group_ad.ad.id', $metrics, adGroup: true),
            'ad_assets' => self::settings('ad_group_ad_asset_view', 'campaign.id, ad_group.id, ad_group_ad.ad.id, ad_group_ad_asset_view.asset, ad_group_ad_asset_view.field_type, ad_group_ad_asset_view.performance_label', adGroup: true),
            'ad_asset_performance' => self::performance('ad_group_ad_asset_view', 'campaign.id, ad_group.id, ad_group_ad.ad.id, ad_group_ad_asset_view.asset, ad_group_ad_asset_view.field_type', $metrics, adGroup: true),
            'campaign_assets' => self::settings('campaign_asset', 'campaign.id, campaign_asset.asset, campaign_asset.field_type, campaign_asset.status'),
            'ad_group_assets' => self::settings('ad_group_asset', 'campaign.id, ad_group.id, ad_group_asset.asset, ad_group_asset.field_type, ad_group_asset.status', adGroup: true),
            'customer_assets' => self::settings('customer_asset', 'customer_asset.asset, customer_asset.field_type, customer_asset.status', campaign: false),
            'asset_details' => self::settings('asset', 'asset.id, asset.name, asset.type, asset.text_asset.text, asset.image_asset.full_size.url, asset.youtube_video_asset.youtube_video_id, asset.youtube_video_asset.youtube_video_title', campaign: false),
            'recommendations' => self::settings('recommendation', 'recommendation.resource_name, recommendation.type, recommendation.campaign, recommendation.ad_group, recommendation.dismissed, recommendation.impact', campaign: false),
            'search_keywords' => self::settings('ad_group_criterion', 'campaign.id, ad_group.id, ad_group_criterion.criterion_id, ad_group_criterion.status, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type, ad_group_criterion.quality_info.quality_score, ad_group_criterion.quality_info.creative_quality_score, ad_group_criterion.quality_info.post_click_quality_score, ad_group_criterion.quality_info.search_predicted_ctr', $search, ['ad_group_criterion.type = KEYWORD', 'ad_group_criterion.negative = FALSE'], adGroup: true),
            'search_keyword_performance' => self::performance('keyword_view', 'campaign.id, ad_group.id, ad_group_criterion.criterion_id, ad_group_criterion.keyword.text, ad_group_criterion.keyword.match_type', $metrics, $search, adGroup: true),
            'historical_quality_score' => self::performance('keyword_view', 'campaign.id, ad_group.id, ad_group_criterion.criterion_id, segments.date', 'metrics.historical_quality_score, metrics.historical_creative_quality_score, metrics.historical_landing_page_quality_score, metrics.historical_search_predicted_ctr', $search, adGroup: true, order: 'keyword_view.resource_name, segments.date'),
            'search_terms' => self::performance('search_term_view', 'campaign.id, ad_group.id, search_term_view.search_term, search_term_view.status, segments.search_term_match_type', $metrics, $search, adGroup: true) + ['fallback_fields' => 'campaign.id, ad_group.id, search_term_view.search_term, '.$metrics],
            'search_term_keywords' => self::performance('search_term_view', 'campaign.id, ad_group.id, search_term_view.search_term, segments.keyword.info.text, segments.keyword.info.match_type', $metrics, $search, adGroup: true),
            'search_match_sources' => self::performance('search_term_view', 'campaign.id, ad_group.id, search_term_view.search_term, segments.search_term_match_source', $metrics, $search, adGroup: true),
            'rsa_assets' => self::settings('ad_group_ad', 'campaign.id, ad_group.id, ad_group_ad.ad.id, ad_group_ad.ad_strength, ad_group_ad.ad.responsive_search_ad.headlines, ad_group_ad.ad.responsive_search_ad.descriptions, ad_group_ad.ad.responsive_search_ad.path1, ad_group_ad.ad.responsive_search_ad.path2', $search, ['ad_group_ad.ad.type = RESPONSIVE_SEARCH_AD'], adGroup: true),
            'shared_negative_lists' => self::settings('shared_set', 'shared_set.id, shared_set.name, shared_set.type, shared_set.status', campaign: false),
            'shared_negative_keywords' => self::settings('shared_criterion', 'shared_criterion.shared_set, shared_criterion.criterion_id, shared_criterion.keyword.text, shared_criterion.keyword.match_type', campaign: false),
            'shared_list_assignments' => self::settings('campaign_shared_set', 'campaign_shared_set.campaign, campaign_shared_set.shared_set, campaign_shared_set.status', campaign: false),
            'account_negatives' => self::settings('customer_negative_criterion', 'customer_negative_criterion.id, customer_negative_criterion.type, customer_negative_criterion.negative_keyword_list.shared_set', campaign: false),
            'ai_max_settings' => self::settings('campaign', 'campaign.id, campaign.ai_max_setting.enable_ai_max, campaign.ai_max_setting.bundling_required', $search),
            'ai_max_search_terms' => self::performance('ai_max_search_term_ad_combination_view', 'campaign.id, ad_group.id, ai_max_search_term_ad_combination_view.search_term, ai_max_search_term_ad_combination_view.landing_page, ai_max_search_term_ad_combination_view.headline', $metrics, $search, adGroup: true),
            'pmax_asset_groups' => self::settings('asset_group', 'campaign.id, asset_group.id, asset_group.name, asset_group.status, asset_group.primary_status, asset_group.primary_status_reasons, asset_group.ad_strength, asset_group.final_urls, asset_group.final_mobile_urls, asset_group.path1, asset_group.path2', $pmax, assetGroup: true),
            'pmax_asset_coverage' => self::settings('asset_group', 'campaign.id, asset_group.id, asset_group.asset_coverage.ad_strength_action_items', $pmax, assetGroup: true),
            'pmax_search_themes' => self::settings('asset_group_signal', 'campaign.id, campaign.name, campaign.status, asset_group.id, asset_group.name, asset_group.status, asset_group_signal.resource_name, asset_group_signal.asset_group, asset_group_signal.search_theme.text, asset_group_signal.approval_status, asset_group_signal.disapproval_reasons', $pmax, ['asset_group_signal.search_theme.text IS NOT NULL'], assetGroup: true),
            'pmax_audience_signals' => self::settings('asset_group_signal', 'campaign.id, campaign.name, campaign.status, asset_group.id, asset_group.name, asset_group.status, asset_group_signal.resource_name, asset_group_signal.asset_group, asset_group_signal.audience.audience', $pmax, ['asset_group_signal.audience.audience IS NOT NULL'], assetGroup: true),
            'pmax_asset_group_performance' => self::performance('asset_group', 'campaign.id, asset_group.id', $metrics, $pmax, assetGroup: true),
            'pmax_asset_group_channels' => self::performance('asset_group', 'campaign.id, asset_group.id, segments.ad_network_type', $metrics, $pmax, assetGroup: true, order: 'asset_group.resource_name, segments.ad_network_type'),
            'pmax_asset_group_assets' => self::settings('asset_group_asset', 'asset_group_asset.asset_group, asset_group_asset.asset, asset_group_asset.field_type, asset_group_asset.status, asset_group_asset.primary_status, asset_group_asset.primary_status_reasons', $pmax, assetGroup: true),
            'pmax_asset_performance' => self::performance('asset_group_asset', 'campaign.id, asset_group.id, asset_group_asset.asset_group, asset_group_asset.asset, asset_group_asset.field_type', $metrics, $pmax, assetGroup: true),
            'pmax_asset_channels' => self::performance('asset_group_asset', 'campaign.id, asset_group.id, asset_group_asset.asset_group, asset_group_asset.asset, asset_group_asset.field_type, segments.ad_network_type', $metrics, $pmax, assetGroup: true),
            'pmax_channel_formats' => self::performance('campaign', 'campaign.id, segments.ad_network_type, segments.ad_using_product_data, segments.ad_using_video', $metrics, $pmax),
            'pmax_top_combinations' => self::settings('asset_group_top_combination_view', 'campaign.id, asset_group.id, asset_group_top_combination_view.asset_group_top_combinations', $pmax, assetGroup: true),
            'pmax_search_queries' => self::performance('campaign_search_term_view', 'campaign.id, campaign_search_term_view.search_term', $metrics, $pmax),
            'search_term_categories' => self::performance('customer_search_term_insight', 'customer_search_term_insight.id, customer_search_term_insight.category_label, segments.campaign', 'metrics.impressions, metrics.clicks, metrics.conversions, metrics.conversions_value, metrics.search_volume', ['PERFORMANCE_MAX', 'SEARCH'], campaign: false),
            'pmax_placements' => self::performance('performance_max_placement_view', 'campaign.id, performance_max_placement_view.placement, performance_max_placement_view.placement_type, performance_max_placement_view.display_name, performance_max_placement_view.target_url', 'metrics.impressions', $pmax),
            'pmax_listing_groups' => self::settings('asset_group_listing_group_filter', 'campaign.id, asset_group.id, asset_group_listing_group_filter.asset_group, asset_group_listing_group_filter.id, asset_group_listing_group_filter.type, asset_group_listing_group_filter.parent_listing_group_filter, asset_group_listing_group_filter.listing_source, asset_group_listing_group_filter.path, asset_group_listing_group_filter.case_value.product_brand.value, asset_group_listing_group_filter.case_value.product_category.category_id, asset_group_listing_group_filter.case_value.product_category.level, asset_group_listing_group_filter.case_value.product_item_id.value, asset_group_listing_group_filter.case_value.product_type.value, asset_group_listing_group_filter.case_value.product_type.level, asset_group_listing_group_filter.case_value.product_custom_attribute.index, asset_group_listing_group_filter.case_value.product_custom_attribute.value, asset_group_listing_group_filter.case_value.webpage.conditions', $pmax, assetGroup: true),
            'pmax_listing_performance' => self::performance('asset_group_product_group_view', 'campaign.id, asset_group.id, asset_group_product_group_view.resource_name', $metrics, $pmax, assetGroup: true),
            'pmax_url_settings' => self::settings('campaign', 'campaign.id, campaign.asset_automation_settings, campaign.brand_guidelines_enabled', $pmax),
            'demand_gen_settings' => self::settings('ad_group', 'campaign.id, ad_group.id, ad_group.optimized_targeting_enabled, ad_group.exclude_demographic_expansion, ad_group.audience_setting.use_audience_grouped, ad_group.demand_gen_ad_group_settings.channel_controls.channel_config, ad_group.demand_gen_ad_group_settings.channel_controls.channel_strategy, ad_group.demand_gen_ad_group_settings.channel_controls.selected_channels.discover, ad_group.demand_gen_ad_group_settings.channel_controls.selected_channels.display, ad_group.demand_gen_ad_group_settings.channel_controls.selected_channels.gmail, ad_group.demand_gen_ad_group_settings.channel_controls.selected_channels.youtube_in_feed, ad_group.demand_gen_ad_group_settings.channel_controls.selected_channels.youtube_in_stream, ad_group.demand_gen_ad_group_settings.channel_controls.selected_channels.youtube_shorts', $demandGen, adGroup: true),
            'demand_gen_channels' => self::performance('ad_group', 'campaign.id, ad_group.id, segments.ad_network_type', $metrics, $demandGen, adGroup: true, order: 'ad_group.resource_name, segments.ad_network_type'),
            'demand_gen_creatives' => self::settings('ad_group_ad', 'campaign.id, ad_group.id, ad_group_ad.ad.id, ad_group_ad.ad.demand_gen_multi_asset_ad.marketing_images, ad_group_ad.ad.demand_gen_multi_asset_ad.square_marketing_images, ad_group_ad.ad.demand_gen_multi_asset_ad.portrait_marketing_images, ad_group_ad.ad.demand_gen_multi_asset_ad.logo_images, ad_group_ad.ad.demand_gen_multi_asset_ad.headlines, ad_group_ad.ad.demand_gen_multi_asset_ad.descriptions, ad_group_ad.ad.demand_gen_multi_asset_ad.business_name, ad_group_ad.ad.demand_gen_multi_asset_ad.call_to_action_text, ad_group_ad.ad.demand_gen_carousel_ad.headline, ad_group_ad.ad.demand_gen_carousel_ad.description, ad_group_ad.ad.demand_gen_carousel_ad.carousel_cards, ad_group_ad.ad.demand_gen_video_responsive_ad.headlines, ad_group_ad.ad.demand_gen_video_responsive_ad.long_headlines, ad_group_ad.ad.demand_gen_video_responsive_ad.descriptions, ad_group_ad.ad.demand_gen_video_responsive_ad.videos, ad_group_ad.ad.demand_gen_product_ad.headline, ad_group_ad.ad.demand_gen_product_ad.description', $demandGen, adGroup: true),
            'demand_gen_reach' => self::performance('campaign', 'campaign.id', 'metrics.unique_users, metrics.average_impression_frequency_per_user', $demandGen),
            'video_engagement' => self::performance('ad_group_ad', 'campaign.id, ad_group.id, ad_group_ad.ad.id', 'metrics.video_trueview_views, metrics.video_trueview_view_rate, metrics.video_quartile_p25_rate, metrics.video_quartile_p50_rate, metrics.video_quartile_p75_rate, metrics.video_quartile_p100_rate, metrics.engagements, metrics.interactions', ['DEMAND_GEN', 'VIDEO'], adGroup: true),
            'placements' => self::performance('detail_placement_view', 'campaign.id, ad_group.id, detail_placement_view.placement, detail_placement_view.placement_type, detail_placement_view.display_name', $metrics, ['DEMAND_GEN', 'DISPLAY', 'VIDEO'], adGroup: true) + ['fallback_fields' => 'campaign.id, ad_group.id, detail_placement_view.placement, '.$metrics],
            'placement_groups' => self::performance('group_placement_view', 'campaign.id, ad_group.id, group_placement_view.placement, group_placement_view.placement_type, group_placement_view.display_name', $metrics, ['DEMAND_GEN', 'DISPLAY', 'VIDEO'], adGroup: true),
            'shopping_products' => self::performance('shopping_performance_view', 'campaign.id, segments.product_item_id, segments.product_title, segments.product_brand, segments.product_merchant_id', $metrics, $shopping) + ['fallback_fields' => 'campaign.id, segments.product_item_id, '.$metrics],
            'shopping_product_feed_dimensions' => self::performance('shopping_performance_view', 'campaign.id, segments.product_item_id, segments.product_merchant_id, segments.product_channel, segments.product_feed_label', $metrics, $shopping),
            'shopping_product_country' => self::performance('shopping_performance_view', 'campaign.id, segments.product_item_id, segments.product_merchant_id, segments.product_country', $metrics, $shopping),
            'shopping_settings' => self::settings('campaign', 'campaign.id, campaign.shopping_setting.merchant_id, campaign.shopping_setting.feed_label, campaign.shopping_setting.campaign_priority, campaign.shopping_setting.enable_local', $shopping),
            'shopping_product_status' => self::settings('shopping_product', 'shopping_product.merchant_center_id, shopping_product.item_id, shopping_product.title, shopping_product.brand, shopping_product.feed_label, shopping_product.availability, shopping_product.status, shopping_product.issues, shopping_product.price_micros, shopping_product.currency_code, shopping_product.product_type_level1, shopping_product.category_level1', $shopping, campaign: false),
            'shopping_listing_performance' => self::performance('product_group_view', 'campaign.id, ad_group.id, ad_group_criterion.criterion_id', $metrics, ['SHOPPING'], adGroup: true),
        ];
    }

    private static function settings(string $resource, string $fields, array $types = [], array $conditions = [], bool $campaign = true, bool $adGroup = false, bool $assetGroup = false, ?string $order = null): array
    {
        return ['resource' => $resource, 'fields' => $fields, 'types' => $types, 'conditions' => $conditions, 'campaign' => $campaign, 'ad_group' => $adGroup, 'asset_group' => $assetGroup, 'order' => $order];
    }

    private static function performance(string $resource, string $fields, string $metrics, array $types = [], bool $campaign = true, bool $adGroup = false, bool $assetGroup = false, ?string $order = null): array
    {
        return self::settings($resource, "$fields, $metrics", $types, campaign: $campaign, adGroup: $adGroup, assetGroup: $assetGroup, order: $order) + ['period_metrics' => true];
    }

    public function read(AdAccount $account, array $range, int $limit, ?string $report, ?string $cursor, array $filters): array
    {
        if ($report !== null) {
            return $this->readOne($account, $range, $limit, $report, $cursor, $filters);
        }
        $started = microtime(true);
        $reports = [];
        $remaining = $limit;
        do {
            $result = $this->readOne($account, $range, $remaining, null, $cursor, $filters);
            if (! isset($result['data'])) {
                return $result;
            }
            $reports[] = $result['data'];
            $remaining -= count($result['data']['rows']);
            $cursor = $result['next_cursor'];
        } while ($cursor && $remaining > 0 && count($reports) < 6 && microtime(true) - $started < 10 && ! $result['data']['has_more_rows']);

        unset($result['data']);
        $result['reports'] = $reports;

        return $result;
    }

    private function readOne(AdAccount $account, array $range, int $limit, ?string $report, ?string $cursor, array $filters): array
    {
        $catalog = self::reports();
        if ($report !== null && ! isset($catalog[$report])) {
            throw ValidationException::withMessages(['report' => 'Unknown Google audit report.']);
        }
        $signature = hash('sha256', json_encode(['native-rest-v2', $account->id, $account->platform_connection_id, $account->external_id, $range, $report, $filters]));
        $base = ['account_id' => $account->id, 'platform' => 'google', 'currency' => $account->currency, 'source' => 'google_ads_api_v23', 'period' => $range, 'cost_unit' => 'micros of account currency', 'note' => 'Settings are current. Metrics are native Google attribution; do not sum overlapping asset or audience rows.'];
        $state = $cursor ? $this->decodeCursor($cursor, $signature) : null;
        if (! config('audit_mcp.provider_reads') || ! $account->connection) {
            return $base + ['status' => 'unavailable', 'reason' => 'Provider diagnostics are disabled or the account has no connection.', 'next_cursor' => null];
        }

        try {
            $fetch = $this->fetcher($account);
            if ($state === null) {
                $names = $report !== null ? [$report] : $this->applicableReports($account, $fetch, $catalog, $filters);
                $state = ['signature' => $signature, 'reports' => $names, 'index' => 0, 'token' => '', 'offset' => 0, 'outcomes' => []];
            }
            $name = $state['reports'][$state['index']];
            $definition = $catalog[$name];
            $query = $this->query($definition, $range, $filters, (bool) ($state['fallback'] ?? false));
            try {
                $page = $query === null ? ['rows' => [], 'page_rows' => 0, 'provider_next_token' => '', 'as_of' => now()->toIso8601String()] : $this->page($account, $fetch, $query, $state['token'], $state['offset'], $limit);
            } catch (ApiException $error) {
                if ($error->getStatus() !== 'INVALID_ARGUMENT' || ! isset($definition['fallback_fields']) || ! empty($state['fallback']) || $state['offset'] || $state['token']) {
                    throw $error;
                }
                $state['fallback'] = true;
                $state['fallback_codes'] = $error instanceof GoogleAuditQueryException ? $error->providerErrorCodes : [];
                $query = $this->query($definition, $range, $filters, true);
                $page = $this->page($account, $fetch, $query, '', 0, $limit);
            }
            $rows = $page['rows'];
            $nextOffset = $state['offset'] + count($rows);
            $more = $nextOffset < $page['page_rows'] || $page['provider_next_token'] !== '';
            $result = ['report' => $name, 'resource' => $definition['resource'], 'kind' => isset($definition['period_metrics']) ? 'performance' : 'settings', 'status' => $more ? 'partial' : ($rows || $state['offset'] || $state['token'] ? 'observed' : 'empty'), 'rows' => $rows, 'returned_rows' => count($rows), 'has_more_rows' => $more, 'as_of' => $page['as_of'], 'applied_filters' => $this->appliedFilters($definition, $filters)];
            if (! empty($state['fallback'])) {
                $result['coverage_note'] = 'Google rejected the full field combination. The rows contain the supported core report at the listed grain.';
                $result['omitted_fields'] = array_values(array_diff(explode(', ', $definition['fields']), explode(', ', $definition['fallback_fields'])));
                $result['provider_error_codes'] = $state['fallback_codes'] ?? [];
                if ($definition['resource'] === 'shopping_performance_view') {
                    $result['coverage_note'] .= ' The fallback includes all product-bearing campaign types within the selected account or campaign.';
                }
                $result['status'] = 'partial';
            }
            if ($name === 'pmax_audience_signals' && $rows) {
                $result['audience_definitions'] = $this->linkedAudienceDefinitions($account, $fetch, $rows, $catalog['audience_definitions']);
                if ($result['audience_definitions']['status'] === 'partial') {
                    $state['outcomes'][$name] = 'partial';
                }
            }
            if ($name === 'change_history') {
                $result['coverage_note'] = 'Google retains change events for 30 days and limits each query to 10,000 events.';
                $result['effective_start'] = max($range[0], now()->subDays(29)->toDateString());
                if ($query === null) {
                    $result['status'] = 'unavailable';
                } elseif (! $more && ($range[0] < $result['effective_start'] || $page['page_rows'] >= 10000)) {
                    $result['status'] = 'partial';
                }
            }
            if (in_array($name, ['campaign_channels', 'pmax_asset_group_channels', 'pmax_asset_channels', 'pmax_channel_formats'], true) && $range[0] < '2025-06-01') {
                $result['coverage_note'] = 'Performance Max channel reporting is only available from June 1, 2025.';
            }

            if ($nextOffset < $page['page_rows']) {
                $state['offset'] = $nextOffset;
            } elseif ($page['provider_next_token'] !== '') {
                $state['token'] = $page['provider_next_token'];
                $state['offset'] = 0;
            } else {
                $state['outcomes'][$name] = ($state['outcomes'][$name] ?? null) === 'partial' ? 'partial' : $result['status'];
                $this->advance($state);
            }
        } catch (Throwable $error) {
            if ($state === null) {
                return $base + ['status' => 'unavailable', 'reason' => 'Google Ads connection could not be initialized.', 'next_cursor' => null];
            }
            $name = $state['reports'][$state['index']];
            $result = ['report' => $name, 'status' => 'unavailable', 'reason' => 'Google rejected the report, pagination expired, or the request timed out. Check field support and account permissions.', 'rows' => [], 'has_more_rows' => false, 'error_type' => class_basename($error)];
            if ($error instanceof ApiException) {
                $result['provider_status'] = $error->getStatus();
            }
            if ($error instanceof GoogleAuditQueryException) {
                $result['provider_error_codes'] = $error->providerErrorCodes;
            }
            $result['recovery'] = 'Retry this report using category google_report. For campaign-specific evidence, pass the native provider_campaign_id or provider_asset_group_id when supported.';
            $state['outcomes'][$name] = 'unavailable';
            $this->advance($state);
        }

        $next = $state['index'] < count($state['reports']) ? Crypt::encryptString(json_encode($state)) : null;

        $incomplete = array_intersect(['unavailable', 'partial'], $state['outcomes']) !== [];

        return $base + ['status' => $next || $incomplete ? 'partial' : 'complete', 'data' => $result, 'report_manifest' => $state['reports'], 'report_outcomes' => $state['outcomes'], 'next_cursor' => $next];
    }

    protected function fetcher(AdAccount $account): GoogleFetchService
    {
        $credentials = $account->connection->credentials;
        $client = GoogleAdsClientFactory::fromRefreshToken($credentials['refresh_token'], $account->manager_external_id ?? $credentials['login_customer_id'] ?? $account->connection->manager_external_id);

        return new GoogleFetchService($client, $account->external_id);
    }

    private function applicableReports(AdAccount $account, GoogleFetchService $fetch, array $catalog, array $filters): array
    {
        try {
            $query = 'SELECT campaign.id, campaign.advertising_channel_type FROM campaign'.(isset($filters['campaign']) ? ' WHERE campaign.id = '.$filters['campaign'] : '');
            $page = $this->page($account, $fetch, $query, '', 0, 1000);
            $types = array_unique(array_filter(array_column(array_column($page['rows'], 'campaign'), 'advertisingChannelType')));
            if ($page['provider_next_token'] === '' && $page['page_rows'] === count($page['rows']) && $types !== []) {
                return array_keys(array_filter($catalog, fn ($definition) => $definition['types'] === [] || array_intersect($types, $definition['types']) !== []));
            }
        } catch (Throwable) {
            // Query every report if campaign inventory is unavailable; no campaign type is silently omitted.
        }

        return array_keys($catalog);
    }

    private function query(array $definition, array $range, array $filters, bool $fallback = false): ?string
    {
        $conditions = $definition['conditions'];
        if ($definition['resource'] === 'change_event') {
            $start = max($range[0], now()->subDays(29)->toDateString());
            if ($start > $range[1]) {
                return null;
            }
            $conditions[] = "change_event.change_date_time BETWEEN '$start 00:00:00' AND '{$range[1]} 23:59:59'";
        }
        if (isset($definition['period_metrics'])) {
            $conditions[] = "segments.date BETWEEN '{$range[0]}' AND '{$range[1]}'";
        }
        if ($definition['campaign'] && $definition['types'] !== [] && ! ($fallback && $definition['resource'] === 'shopping_performance_view')) {
            $conditions[] = 'campaign.advertising_channel_type IN ('.implode(', ', $definition['types']).')';
        }
        foreach ($this->appliedFilters($definition, $filters) as $entity => $id) {
            $conditions[] = "$entity.id = $id";
        }

        // Many resource_name fields are not sortable. Google Search page tokens preserve the provider order.
        $order = $fallback ? [] : array_filter(explode(', ', $definition['order'] ?? ''), fn ($field) => $field !== '' && ! str_ends_with($field, '.resource_name'));

        return 'SELECT '.($fallback ? $definition['fallback_fields'] : $definition['fields']).' FROM '.$definition['resource'].($conditions ? ' WHERE '.implode(' AND ', $conditions) : '').($order ? ' ORDER BY '.implode(', ', $order) : '').($definition['resource'] === 'change_event' ? ' LIMIT 10000' : '');
    }

    private function appliedFilters(array $definition, array $filters): array
    {
        return array_filter($filters, fn ($value, $entity) => ($definition[$entity] ?? false) && preg_match('/^[0-9]+$/D', (string) $value), ARRAY_FILTER_USE_BOTH);
    }

    private function page(AdAccount $account, GoogleFetchService $fetch, string $query, string $token, int $offset = 0, int $limit = 100): array
    {
        $load = function () use ($fetch, $query, $token, $offset, $limit) {
            try {
                $page = $fetch->fetchAuditPage($query, $token, $offset, $limit);
            } catch (ApiException $error) {
                if (! in_array($error->getStatus(), ['UNAVAILABLE', 'DEADLINE_EXCEEDED', 'INTERNAL', 'ABORTED', 'UNAUTHENTICATED'], true)) {
                    throw $error;
                }
                $page = $fetch->fetchAuditPage($query, $token, $offset, $limit);
            }

            return $page + ['as_of' => now()->toIso8601String()];
        };
        $key = 'audit-mcp:google-page-slice:'.hash('sha256', json_encode([$account->id, $account->platform_connection_id, $account->external_id, $query, $token, $offset, $limit]));

        return $account->temporary ? $load() : Cache::remember($key, now()->addMinutes(15), $load);
    }

    private function linkedAudienceDefinitions(AdAccount $account, GoogleFetchService $fetch, array $rows, array $definition): array
    {
        $references = array_values(array_unique(array_filter(array_map(fn ($row) => data_get($row, 'assetGroupSignal.audience.audience'), $rows), 'is_string')));
        $definitions = [];
        $providerStatus = null;
        $customer = preg_replace('/\D/', '', $account->external_id);
        $local = array_values(array_filter($references, fn ($reference) => is_string($reference) && preg_match('~^customers/'.preg_quote($customer, '~').'/audiences/[0-9]+$~D', $reference)));
        if ($local !== []) {
            try {
                $query = 'SELECT '.$definition['fields'].' FROM audience WHERE audience.resource_name IN ('.implode(', ', array_map(fn ($reference) => "'$reference'", $local)).')';
                $page = $this->page($account, $fetch, $query, '');
                foreach ($page['rows'] as $row) {
                    $audience = $row['audience'] ?? [];
                    if (in_array($audience['resourceName'] ?? null, $local, true)) {
                        $definitions[$audience['resourceName']] = $audience;
                    }
                }
            } catch (Throwable $error) {
                // Keep the observed signal links even when their definitions are unavailable.
                $providerStatus = $error instanceof ApiException ? $error->getStatus() : class_basename($error);
            }
        }
        $missing = array_values(array_diff($references, array_keys($definitions)));

        return ['status' => $missing ? 'partial' : 'observed', 'rows' => array_values($definitions), 'unresolved_resource_names' => $missing, 'provider_status' => $providerStatus, 'recovery' => $missing ? 'Request audience_definitions with provider_audience_id for each unresolved audience owned by this account.' : null];
    }

    private function decodeCursor(string $cursor, string $signature): array
    {
        try {
            $state = json_decode(Crypt::decryptString($cursor), true, flags: JSON_THROW_ON_ERROR);
            if ($state['signature'] === $signature && isset($state['reports'][$state['index']])) {
                return $state;
            }
        } catch (Throwable) {
            // Cursor validity is independent of Google availability.
        }
        throw ValidationException::withMessages(['diagnostic_cursor' => 'Invalid or mismatched Google audit cursor. Restart the report with the same scope, dates and filters.']);
    }

    private function advance(array &$state): void
    {
        $state['index']++;
        $state['token'] = '';
        $state['offset'] = 0;
        unset($state['fallback'], $state['fallback_codes']);
    }
}
