#!/bin/bash

[ -z "$TEST_NEO4J_HOST" ] && export TEST_NEO4J_HOST=neo4j
[ -z "$TEST_NEO4J_USER" ] && export TEST_NEO4J_USER=neo4j
[ -z "$TEST_NEO4J_PASS" ] && export TEST_NEO4J_PASS=testtest
[ -z "$TEST_NEO4J_VERSION" ] && export TEST_NEO4J_VERSION=5.26
[ -z "$TEST_DRIVER_NAME" ] && export TEST_DRIVER_NAME=php
[ -z "$TEST_DEBUG_NO_BACKEND_TIMEOUT" ] && export TEST_DEBUG_NO_BACKEND_TIMEOUT=1

[ -z "$TEST_DRIVER_REPO" ] && TEST_DRIVER_REPO=$(realpath ..) && export TEST_DRIVER_REPO

# Use realpath for robustness instead of relative paths
TESTKIT_DIR=$(realpath ../testkit)
if [ ! -d "$TESTKIT_DIR" ]; then
    echo "ERROR: testkit directory not found at $TESTKIT_DIR"
    exit 1
fi

cd "$TESTKIT_DIR" || (echo 'cannot cd into testkit' && exit 1)

# Verify tests directory exists
if [ ! -d "$TESTKIT_DIR/tests" ]; then
    echo "ERROR: tests directory not found at $TESTKIT_DIR/tests"
    exit 1
fi

python3 -m venv venv
source venv/bin/activate

# Explicitly set PYTHONPATH to ensure module discovery
export PYTHONPATH="${PYTHONPATH}:${TESTKIT_DIR}"

pip install -r requirements.txt

echo ""
echo "╔════════════════════════════════════════════════════════════════════════════╗"
echo "║                     Neo4j PHP Driver TestKit Suite                        ║"
echo "╚════════════════════════════════════════════════════════════════════════════╝"
echo ""




### Failing/error tests
#python3 -m unittest -vvv \
#       tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_error
#       tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_keep_track_of_session_run \
#      tests.stub.datatypes.test_vector_types.TestVectorTypes.test_vector \
#      tests.stub.datatypes.test_unsupported_type.TestUnsupportedTypes.test_unsupported_type \
#      tests.stub.datatypes.test_temporal_types.TestTemporalTypesV4x4.test_date_time_with_patch \
#      tests.stub.datatypes.test_temporal_types.TestTemporalTypesV4x4.test_date_time_with_patch \
#      tests.stub.datatypes.test_temporal_types.TestTemporalTypesV4x4.test_zoned_date_time \
#
#    tests.neo4j.test_tx_run.TestTxRun.test_should_not_run_valid_query_in_invalid_tx \
#    tests.neo4j.test_tx_run.TestTxRun.test_should_not_commit_a_failure \
#    tests.neo4j.test_tx_run.TestTxRun.test_should_be_able_to_rollback_a_failure \
#    tests.stub.session_run.test_session_run.TestSessionRun.test_raises_error_on_session_run \
#    tests.neo4j.test_authentication.TestAuthenticationBasic.test_error_on_incorrect_credentials \
#    tests.neo4j.test_authentication.TestAuthenticationBasic.test_success_on_basic_token \
#    tests.neo4j.test_authentication.TestAuthenticationBasic.test_success_on_provide_realm_with_basic_token \
#    tests.stub.configuration_hints.test_connection_recv_timeout_seconds.TestDirectConnectionRecvTimeout.test_timeout_unmanaged_tx \
#    tests.stub.configuration_hints.test_connection_recv_timeout_seconds.TestDirectConnectionRecvTimeout.test_timeout_unmanaged_tx_should_fail_subsequent_usage_after_timeout \
#   tests.stub.configuration_hints.test_connection_recv_timeout_seconds.TestRoutingConnectionRecvTimeout.test_in_time_unmanaged_tx \
#   tests.neo4j.test_session_run.TestSessionRun.test_can_return_path \
#    tests.neo4j.test_tx_run.TestTxRun.test_should_be_able_to_rollback_a_failure \
#    tests.stub.basic_query.test_basic_query.TestBasicQuery.test_4x4_populates_path_element_ids_with_long \
#    tests.stub.basic_query.test_basic_query.TestBasicQuery.test_5x0_populates_path_element_ids_with_string
#
#
# Passing tests (commented out)
# python3 -m unittest -vvv \
#
python3 -m unittest -vvv \
     tests.neo4j.test_authentication.TestAuthenticationBasic.test_error_on_incorrect_credentials \
     tests.neo4j.test_authentication.TestAuthenticationBasic.test_success_on_basic_token \
     tests.neo4j.test_authentication.TestAuthenticationBasic.test_success_on_provide_realm_with_basic_token \
     tests.neo4j.test_bookmarks.TestBookmarks.test_can_handle_multiple_bookmarks \
     tests.neo4j.test_bookmarks.TestBookmarks.test_can_obtain_bookmark_after_commit \
     tests.neo4j.test_bookmarks.TestBookmarks.test_can_pass_bookmark_into_next_session \
     tests.neo4j.test_bookmarks.TestBookmarks.test_can_pass_write_bookmark_into_write_session \
     tests.neo4j.test_bookmarks.TestBookmarks.test_fails_on_invalid_bookmark \
     tests.neo4j.test_bookmarks.TestBookmarks.test_fails_on_invalid_bookmark_using_tx_func \
     tests.neo4j.test_bookmarks.TestBookmarks.test_no_bookmark_after_rollback \
     tests.neo4j.test_direct_driver.TestDirectDriver.test_custom_resolver \
     tests.neo4j.test_direct_driver.TestDirectDriver.test_fail_nicely_when_using_http_port \
     tests.neo4j.test_direct_driver.TestDirectDriver.test_multi_db \
     tests.neo4j.test_direct_driver.TestDirectDriver.test_multi_db_non_existing \
     tests.neo4j.test_direct_driver.TestDirectDriver.test_multi_db_various_databases \
     tests.neo4j.test_direct_driver.TestDirectDriver.test_supports_multi_db \
     tests.neo4j.test_session_run.TestSessionRun.test_autocommit_transactions_should_support_metadata \
     tests.neo4j.test_session_run.TestSessionRun.test_can_return_node \
     tests.neo4j.test_session_run.TestSessionRun.test_can_return_relationship \
     tests.neo4j.test_session_run.TestSessionRun.test_fails_on_bad_syntax \
     tests.neo4j.test_session_run.TestSessionRun.test_fails_on_missing_parameter \
     tests.neo4j.test_session_run.TestSessionRun.test_iteration_larger_than_fetch_size \
     tests.neo4j.test_session_run.TestSessionRun.test_iteration_nested \
     tests.neo4j.test_session_run.TestSessionRun.test_iteration_smaller_than_fetch_size \
     tests.neo4j.test_session_run.TestSessionRun.test_long_string \
     tests.neo4j.test_session_run.TestSessionRun.test_partial_iteration \
     tests.neo4j.test_session_run.TestSessionRun.test_recover_from_invalid_query \
     tests.neo4j.test_session_run.TestSessionRun.test_regex_in_parameter \
     tests.neo4j.test_session_run.TestSessionRun.test_regex_inline \
     tests.neo4j.test_session_run.TestSessionRun.test_session_reuse \
     tests.neo4j.test_session_run.TestSessionRun.test_simple_query \
     tests.neo4j.test_session_run.TestSessionRun.test_updates_last_bookmark \
     tests.neo4j.test_summary.TestSummary \
     tests.neo4j.test_tx_func_run.TestTxFuncRun.test_client_exception_rolls_back_change \
     tests.neo4j.test_tx_func_run.TestTxFuncRun.test_does_not_update_last_bookmark_on_rollback \
     tests.neo4j.test_tx_func_run.TestTxFuncRun.test_meta_data \
     tests.neo4j.test_tx_func_run.TestTxFuncRun.test_parameter \
     tests.neo4j.test_tx_func_run.TestTxFuncRun.test_tx_func_configuration \
     tests.neo4j.test_tx_func_run.TestTxFuncRun.test_updates_last_bookmark_on_commit \
     tests.neo4j.test_tx_run.TestTxRun.test_broken_transaction_should_not_break_session \
     tests.neo4j.test_tx_run.TestTxRun.test_can_commit_transaction \
     tests.neo4j.test_tx_run.TestTxRun.test_can_rollback_transaction \
     tests.neo4j.test_tx_run.TestTxRun.test_consume_after_commit \
     tests.neo4j.test_tx_run.TestTxRun.test_does_not_update_last_bookmark_on_failure \
     tests.neo4j.test_tx_run.TestTxRun.test_does_not_update_last_bookmark_on_rollback \
     tests.neo4j.test_tx_run.TestTxRun.test_parallel_queries \
     tests.neo4j.test_tx_run.TestTxRun.test_should_not_allow_run_on_a_commited_tx \
     tests.neo4j.test_tx_run.TestTxRun.test_should_not_allow_run_on_a_rollbacked_tx \
     tests.neo4j.test_tx_run.TestTxRun.test_should_not_commit_a_commited_tx \
     tests.neo4j.test_tx_run.TestTxRun.test_should_not_commit_a_failure \
     tests.neo4j.test_tx_run.TestTxRun.test_should_not_rollback_a_commited_tx \
     tests.neo4j.test_tx_run.TestTxRun.test_should_not_rollback_a_rollbacked_tx \
     tests.neo4j.test_tx_run.TestTxRun.test_should_not_run_valid_query_in_invalid_tx \
     tests.neo4j.test_tx_run.TestTxRun.test_should_fail_run_in_a_commited_tx \
     tests.neo4j.test_tx_run.TestTxRun.test_should_fail_run_in_a_rollbacked_tx \
     tests.neo4j.test_tx_run.TestTxRun.test_should_fail_to_run_query_for_invalid_bookmark \
     tests.neo4j.test_tx_run.TestTxRun.test_simple_query \
     tests.neo4j.test_tx_run.TestTxRun.test_tx_configuration \
     tests.neo4j.test_tx_run.TestTxRun.test_unconsumed_result \
     tests.neo4j.test_tx_run.TestTxRun.test_updates_last_bookmark_on_commit \
     tests.stub.basic_query.test_basic_query.TestBasicQuery.test_4x4_populates_node_element_id_with_id \
     tests.stub.basic_query.test_basic_query.TestBasicQuery.test_4x4_populates_rel_element_id_with_id \
     tests.stub.basic_query.test_basic_query.TestBasicQuery.test_5x0_populates_node_element_id_with_string \
     tests.stub.session_run.test_session_run.TestSessionRun.test_discard_on_session_close_unfinished_result \
     tests.stub.session_run.test_session_run.TestSessionRun.test_discard_on_session_close_untouched_result \
     tests.stub.session_run.test_session_run.TestSessionRun.test_no_discard_on_session_close_finished_result \
     tests.stub.session_run.test_session_run.TestSessionRun.test_raises_error_on_session_run \
     tests.stub.bookmarks.test_bookmarks_v4.TestBookmarksV4.test_bookmarks_on_unused_sessions_are_returned \
     tests.stub.bookmarks.test_bookmarks_v4.TestBookmarksV4.test_bookmarks_session_run \
     tests.stub.bookmarks.test_bookmarks_v4.TestBookmarksV4.test_sequence_of_writing_and_reading_tx \
     tests.stub.bookmarks.test_bookmarks_v5.TestBookmarksV5.test_bookmarks_can_be_set \
     tests.stub.bookmarks.test_bookmarks_v5.TestBookmarksV5.test_last_bookmark \
     tests.stub.bookmarks.test_bookmarks_v5.TestBookmarksV5.test_sequence_of_writing_and_reading_tx \
     tests.stub.bookmarks.test_bookmarks_v5.TestBookmarksV5.test_send_and_receive_bookmarks_write_tx \
     tests.stub.bookmarks.test_bookmarks_v5.TestBookmarksV5.test_send_and_receive_multiple_bookmarks_write_tx \
     tests.stub.connectivity_check.test_get_server_info.TestGetServerInfo.test_direct_no_server \
     tests.stub.connectivity_check.test_get_server_info.TestGetServerInfo.test_direct_raises_error \
     tests.stub.connectivity_check.test_get_server_info.TestGetServerInfo.test_direct \
     tests.stub.connectivity_check.test_get_server_info.TestGetServerInfo.test_routing_no_server \
     tests.stub.connectivity_check.test_get_server_info.TestGetServerInfo.test_routing_raises_error \
     tests.stub.connectivity_check.test_get_server_info.TestGetServerInfo.test_routing \
     tests.stub.configuration_hints.test_connection_recv_timeout_seconds.TestDirectConnectionRecvTimeout.test_in_time \
     tests.stub.configuration_hints.test_connection_recv_timeout_seconds.TestDirectConnectionRecvTimeout.test_in_time_unmanaged_tx \
     tests.stub.configuration_hints.test_connection_recv_timeout_seconds.TestDirectConnectionRecvTimeout.test_in_time_managed_tx_retry \
     tests.stub.configuration_hints.test_connection_recv_timeout_seconds.TestRoutingConnectionRecvTimeout.test_in_time \
     tests.stub.configuration_hints.test_connection_recv_timeout_seconds.TestRoutingConnectionRecvTimeout.test_in_time_managed_tx_retry \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_disconnect_on_pull \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_disconnect_on_tx_run \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_disconnect_on_tx_pull \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_disconnect_session_on_tx_commit \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_client_says_goodbye \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_disconnect_session_on_pull_after_record \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_disconnect_on_tx_begin \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_disconnect_session_on_tx_pull_after_record \
     tests.stub.disconnects.test_disconnects.TestDisconnects.test_fail_on_reset \
     tests.stub.iteration.test_result_list.TestResultList.test_result_list_with_0_records \
     tests.stub.iteration.test_result_list.TestResultList.test_result_list_with_1_records \
     tests.stub.iteration.test_result_list.TestResultList.test_result_list_with_2_records \
     tests.stub.iteration.test_result_list.TestResultList.test_session_run_result_list_pulls_all_records_at_once \
     tests.stub.iteration.test_result_list.TestResultList.test_session_run_result_list_pulls_all_records_at_once_next_before_list \
     tests.stub.iteration.test_result_single.TestResultSingle.test_result_single_with_0_records \
     tests.stub.iteration.test_result_single.TestResultSingle.test_result_single_with_1_records \
     tests.stub.iteration.test_result_single.TestResultSingle.test_result_single_with_2_records \
     tests.stub.iteration.test_result_optional_single.TestResultSingleOptional.test_result_single_optional_with_0_records \
     tests.stub.iteration.test_result_optional_single.TestResultSingleOptional.test_result_single_optional_with_1_records \
     tests.stub.iteration.test_result_optional_single.TestResultSingleOptional.test_result_single_optional_with_2_records \
     tests.stub.iteration.test_result_peek.TestResultPeek.test_result_peek_with_0_records \
     tests.stub.iteration.test_result_peek.TestResultPeek.test_result_peek_with_1_records \
     tests.stub.iteration.test_result_peek.TestResultPeek.test_result_peek_with_2_records \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_error \
     tests.stub.iteration.test_iteration_tx_run.TestIterationTxRun.test_batch \
     tests.stub.iteration.test_iteration_tx_run.TestIterationTxRun.test_all \
     tests.stub.iteration.test_iteration_tx_run.TestIterationTxRun.test_all_slow_connection \
     tests.stub.iteration.test_iteration_tx_run.TestIterationTxRun.test_nested \
     tests.stub.iteration.test_iteration_tx_run.TestIterationTxRun.test_nested_using_list \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_full_batch \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_half_batch \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_empty_batch \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_error \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_all \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_all_slow_connection \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_nested \
     tests.stub.iteration.test_iteration_session_run.TestIterationSessionRun.test_nested_using_list \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetry.test_execute_read \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetry.test_execute_write \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetry.test_begin_transaction \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetry.test_session_run \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetry.test_execute_query \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetry.test_execute_read_retry \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetry.test_execute_write_retry \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetry.test_execute_query_retry \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_execute_query_retry \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_execute_read \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_execute_write \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_begin_transaction \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_session_run \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_execute_query \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_execute_read_retry \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_execute_write_retry \
     tests.stub.driver_parameters.telemetry.test_telemetry.TestTelemetryRouting.test_execute_query_retry \
     tests.stub.datatypes.test_vector_types.TestVectorTypes.test_vector \
     tests.stub.datatypes.test_unsupported_type.TestUnsupportedTypes.test_unsupported_type \
     tests.stub.datatypes.test_temporal_types.TestTemporalTypesV4x4.test_date_time_with_patch \
     tests.stub.datatypes.test_temporal_types.TestTemporalTypesV4x4.test_date_time_with_patch \
     tests.stub.datatypes.test_temporal_types.TestTemporalTypesV4x4.test_zoned_date_time \
     tests.stub.driver_parameters.test_client_agent_strings.TestClientAgentStringsV5x2.test_default_user_agent \
     tests.stub.driver_parameters.test_client_agent_strings.TestClientAgentStringsV5x2.test_custom_user_agent \
     tests.stub.driver_parameters.test_client_agent_strings.TestClientAgentStringsV5x3.test_default_user_agent \
     tests.stub.driver_parameters.test_client_agent_strings.TestClientAgentStringsV5x3.test_custom_user_agent \
     tests.stub.driver_parameters.test_client_agent_strings.TestClientAgentStringsV5x3.test_bolt_agent \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_keep_track_of_session_run \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_keep_track_of_tx_in_sequence \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_not_replace_bookmarks_with_empty_bookmarks \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_keep_track_of_tx_in_parallel \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_manage_explicitly_session_bookmarks \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_ignore_bookmark_manager_not_set_in_a_session \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_use_initial_bookmark_set_in_the_first_tx \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_send_all_bookmarks_and_replace_it_by_the_new_one \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_handle_database_redirection_in_tx \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_handle_database_redirection_in_session_run \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_resolve_database_name_with_bookmarks \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_enrich_bookmarks_with_bookmark_supplier_result \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_not_change_bmm_state_with_supplied_bookmarks \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_call_bookmarks_consumer_when_new_bookmarks_arrive \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_should_call_bookmarks_consumer_for_default_db \
     tests.stub.driver_parameters.test_bookmark_manager.TestNeo4jBookmarkManager.test_multiple_bookmark_manager \
     tests.stub.driver_parameters.test_liveness_check.TestLivenessCheck.test_no_timeout \
     tests.stub.driver_parameters.test_liveness_check.TestLivenessCheck.test_timeout \
     tests.stub.driver_parameters.test_liveness_check.TestLivenessCheck.test_timeout_with_re_auth \
     tests.stub.driver_parameters.test_liveness_check.TestLivenessCheckRouting.test_no_timeout \
     tests.stub.driver_parameters.test_liveness_check.TestLivenessCheckRouting.test_timeout \
     tests.stub.driver_parameters.test_liveness_check.TestLivenessCheckRouting.test_timeout_with_re_auth \
     tests.neo4j.test_bookmarks.TestBookmarks.test_can_pass_read_bookmark_into_write_session \
     tests.stub.bookmarks.test_bookmarks_v5.TestBookmarksV5.test_send_and_receive_bookmarks_read_tx \
     tests.stub.session_run_parameters.test_session_run_parameters.TestSessionRunParameters.test_bookmarks \
     tests.stub.tx_begin_parameters.test_tx_begin_parameters.TestTxBeginParameters.test_bookmarks \
     tests.stub.bookmarks.test_bookmarks_v4.TestBookmarksV4.test_bookmarks_tx_run \
     tests.stub.bookmarks.test_bookmarks_v4.TestBookmarksV4.test_bookmarks_tx_func \
     tests.stub.routing.test_routing_v5x0.RoutingV5x0.test_should_send_system_bookmark_with_route \
     tests.stub.routing.test_routing_v5x0.RoutingV5x0.test_should_use_write_session_mode_and_initial_bookmark_when_writing_using_tx_run \
     tests.stub.routing.test_routing_v5x0.RoutingV5x0.test_should_use_read_session_mode_and_initial_bookmark_when_reading_using_tx_run \
     tests.stub.routing.test_routing_v5x0.RoutingV5x0.test_should_pass_bookmark_from_tx_to_tx_using_tx_run \
     tests.stub.routing.test_routing_v5x0.RoutingV5x0.test_should_successfully_send_multiple_bookmarks \
     tests.stub.routing.test_routing_v5x0.RoutingV5x0.test_should_fail_with_routing_failure_on_invalid_bookmark_discovery_failure \
     tests.stub.routing.test_routing_v5x0.RoutingV5x0.test_should_fail_with_routing_failure_on_invalid_bookmark_mixture_discovery_failure \
     tests.stub.routing.test_routing_v5x0.RoutingV5x0.test_should_ignore_system_bookmark_when_getting_rt_for_multi_db

EXIT_CODE="$?"

echo ""
if [ "$EXIT_CODE" -eq 0 ]; then
    echo "╔════════════════════════════════════════════════════════════════════════════╗"
    echo "║                          ✓ ALL TESTS PASSED                                ║"
    echo "╚════════════════════════════════════════════════════════════════════════════╝"
else
    echo "╔════════════════════════════════════════════════════════════════════════════╗"
    echo "║                          ✗ SOME TESTS FAILED                               ║"
    echo "╚════════════════════════════════════════════════════════════════════════════╝"
fi
echo ""

exit "$EXIT_CODE"
