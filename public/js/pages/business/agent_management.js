"use strict";

// Agent Management Utility Class
class AgentManager {
    constructor() {
        this.csrfToken = $('meta[name="csrf-token"]').attr('content');
        this.initializeEventListeners();
    }

    initializeEventListeners() {
        // Handle form submissions on button click (not form submit)
        $(document).on('click', '#kt_modal_invite_agent_submit_button', this.handleInviteFormSubmission.bind(this));
    }


    handleInviteFormSubmission(e) {
        e.preventDefault();
        
        const form = document.getElementById('kt_modal_invite_agent_form');
        if (!form.checkValidity()) { form.reportValidity(); return; }
        const formData = new FormData(form);
        const submitButton = e.currentTarget;
        
        // Set loading state
        this.setButtonLoadingState(submitButton, true);
        
        $.ajax({
            url: '/agents/invite',
            method: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            headers: {
                'X-CSRF-TOKEN': this.csrfToken
            },
            success: (response) => this.handleInviteSubmissionSuccess(response),
            error: (xhr) => this.handleInviteError(xhr),
            complete: () => this.setButtonLoadingState(submitButton, false)
        });
    }


    handleInviteSubmissionSuccess(response) {
        if (response.status === 200) {
            this.showSuccessAlert(response.message || 'Invitation sent.').then(() => {
                $('#kt_modal_invite_agent').modal('hide');
                document.getElementById('kt_modal_invite_agent_form')?.reset();
                window.location.reload();
            });
        }
    }


    handleInviteError(xhr) {
        const errors = xhr.responseJSON && xhr.responseJSON.errors;
        const message = errors ? Object.values(errors).flat().join(' ') : ((xhr.responseJSON && xhr.responseJSON.message) || 'The invitation could not be sent.');
        if (window.Swal) Swal.fire({ icon: 'error', text: message }); else alert(message);
    }

    // Utility methods
    setButtonLoadingState(button, isLoading) {
        if (isLoading) {
            button.setAttribute('data-kt-indicator', 'on');
            button.disabled = true;
        } else {
            button.removeAttribute('data-kt-indicator');
            button.disabled = false;
        }
    }

    showSuccessAlert(message) {
        return Swal.fire({
            text: message,
            icon: "success",
            buttonsStyling: false,
            confirmButtonText: "Ok, got it!",
            customClass: {
                confirmButton: "btn btn-primary"
            }
        });
    }

    showErrorAlert(message) {
        return Swal.fire({
            text: message,
            icon: "error",
            buttonsStyling: false,
            confirmButtonText: "Ok, got it!",
            customClass: {
                confirmButton: "btn btn-primary"
            }
        });
    }
}


var KTAgentsList = function() {
    var container = document.getElementById('agents-results');
    var filterStatus = '';
    var filterDepartment = '';

    var fetchAgents = function() {
        $.ajax({
            url: '/agents/data',
            method: 'GET',
            data: {
                search: document.querySelector('[data-kt-agents-table-filter="search"]').value,
                status: filterStatus,
                department: filterDepartment
            },
            success: function(response) {
                var agents = response.data || [];
                
                // Check if no agents exist
                if (agents.length === 0) {
                    container.innerHTML = `
                        <div class="col-12">
                            <div class="card rounded crm-agent-empty-card">
                                <div class="card-body text-center py-15">
                                    <span class="crm-agent-empty-icon mb-5">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none">
                                            <path opacity="0.3" d="M22 12C22 17.5 17.5 22 12 22S2 17.5 2 12S6.5 2 12 2S22 6.5 22 12ZM12 7C10.3 7 9 8.3 9 10C9 11.7 10.3 13 12 13C13.7 13 15 11.7 15 10C15 8.3 13.7 7 12 7Z" fill="black"></path>
                                            <path d="M12 22C14.6 22 17 21 18.7 19.4C17.9 16.9 15.2 15 12 15C8.8 15 6.09999 16.9 5.3 19.4C6.99999 21 9.4 22 12 22Z" fill="black"></path>
                                        </svg>
                                    </span>
                                    <h3 class="text-gray-800 fw-bold mb-3">No Agents Found</h3>
                                    <div class="text-gray-600 fw-semibold fs-6 mb-7">
                                        Get started by setting up your agent management system
                                    </div>
                                    <div class="mb-5 d-flex flex-column align-items-center ">
                                        <div class="d-flex align-items-center mb-3 justify-content-center">
                                            <span class="badge badge-circle badge-primary me-3">1</span>
                                            <span class="text-gray-700 fw-semibold">Configure departments, roles, and locations</span>
                                        </div>
                                        <div class="d-flex align-items-center justify-content-center">
                                            <span class="badge badge-circle badge-primary me-3">2</span>
                                            <span class="text-gray-700 fw-semibold">Add your first agent</span>
                                        </div>
                                    </div>
                                    <div class="d-flex flex-column align-items-center gap-3">
                                        <a href="/agents/commissions" class="btn btn-light crm-agent-secondary-action">
                                            <i class="bi bi-cash-coin me-2"></i>Commissions
                                        </a>
                                        <a href="/agents/onboarding" class="btn btn-primary">
                                            <i class="bi bi-plus-circle-fill me-2"></i>Add First Agent
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    `;
                    return;
                }
                
                var html = '<div class="row g-6">';
                // Agent names and settings are typed by users, so escape them before building HTML.
                const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
                agents.forEach(function(agent) {
                    // Get initials for avatar
                    let initials = (agent.first_name && agent.last_name)
                        ? agent.first_name.charAt(0).toUpperCase() + agent.last_name.charAt(0).toUpperCase()
                        : 'A';

                    initials = esc(initials);
                    // Agents with a sign-in are team members who also work as agents.
                    const loginBadge = agent.has_login
                        ? '<span class="badge badge-light-info ms-1" title="This agent can sign in">Has sign-in</span>'
                        : '<span class="badge badge-light ms-1" title="External agent without a sign-in">No sign-in</span>';
                    const teamLine = agent.lead ? 'Reports to ' + esc(agent.lead) : (agent.team_size ? 'Leads a team of ' + agent.team_size : '');

                    // Status badge
                    let statusBadge = '';
                    switch (agent.status) {
                        case 'active':
                            statusBadge = '<span class="badge badge-light-success">Active</span>'; break;
                        case 'on_leave':
                            statusBadge = '<span class="badge badge-light-warning">On Leave</span>'; break;
                        case 'suspended':
                            statusBadge = '<span class="badge badge-light-danger">Suspended</span>'; break;
                        default:
                            statusBadge = `<span class="badge badge-light-secondary">${esc(agent.status)}</span>`;
                    }

                    html += `
                        <div class="col-12 col-lg-6 col-xxl-4">
                            <article class="card crm-agent-card h-100">
                                <div class="card-body crm-agent-card-body">
                                    <div class="crm-agent-identity">
                                        <span class="crm-agent-avatar">${initials}</span>
                                        <div class="crm-agent-identity-copy">
                                            <a href="/agents/profile/${encodeURIComponent(agent.encrypted_id)}" class="crm-agent-name">${esc(agent.full_name)}</a>
                                            <span class="crm-agent-role">${esc(agent.kind)}</span>
                                            ${teamLine ? `<span class="crm-agent-location"><i class="bi bi-people" aria-hidden="true"></i>${teamLine}</span>` : ''}
                                        </div>
                                        <div class="crm-agent-status">${statusBadge}${loginBadge}</div>
                                    </div>
                                    <div class="crm-agent-metrics">
                                        <div class="crm-agent-metric"><strong>${agent.open_leads}</strong><span>Open leads</span></div>
                                        <div class="crm-agent-metric"><strong>${agent.team_size}</strong><span>Sub-agents</span></div>
                                    </div>
                                    <div class="crm-agent-card-footer">
                                        <span><i class="bi bi-calendar3" aria-hidden="true"></i>Joined ${agent.start_date ? new Date(agent.start_date).toLocaleDateString() : 'N/A'}</span>
                                        <a href="/agents/profile/${encodeURIComponent(agent.encrypted_id)}" class="crm-agent-profile-link">View profile<i class="bi bi-arrow-right" aria-hidden="true"></i></a>
                                    </div>
                                </div>
                            </article>
                        </div>
                    `;
                });
                html += '</div>';
                container.innerHTML = html;
            },
            error: function() {
                container.innerHTML = `
                    <div class="alert alert-danger d-flex align-items-center p-5">
                        <i class="bi bi-exclamation-triangle-fill fs-2x me-4"></i>
                        <div>
                            <h4 class="mb-1 text-danger">Error Loading Agents</h4>
                            <span class="text-gray-700">There was a problem loading the agents. Please try again.</span>
                        </div>
                    </div>
                `;
            }
        });
    };

    var handleSearch = function() {
        const filterSearch = document.querySelector('[data-kt-agents-table-filter="search"]');
        if (filterSearch) {
            filterSearch.addEventListener('keyup', function(e) {
                fetchAgents();
            });
        }
    };

    var handleFilter = function() {
        filterStatus = document.querySelector('[data-kt-agents-table-filter="status"]');
        filterDepartment = document.querySelector('[data-kt-agents-table-filter="department"]');
        var filterButton = document.querySelector('[data-kt-agents-table-filter="filter"]');
        var resetButton = document.querySelector('[data-kt-agents-table-filter="reset"]');

        if (!filterStatus || !filterDepartment || !filterButton || !resetButton) {
            return;
        }

        filterButton.addEventListener('click', function() {
            var statusValue = filterStatus.value;
            var departmentValue = filterDepartment.value;

            filterStatus = statusValue;
            filterDepartment = departmentValue;

            fetchAgents();
        });

        resetButton.addEventListener('click', function() {
            filterStatus.value = '';
            filterDepartment.value = '';
            $(filterStatus).trigger('change');
            $(filterDepartment).trigger('change');

            filterStatus = '';
            filterDepartment = '';

            fetchAgents();
        });
    };

    return {
        init: function() {
            if (!container) {
                return;
            }
            fetchAgents();
            handleSearch();
            handleFilter();
        },
        refresh: function() {
            fetchAgents();
        }
    }
}();

// Initialize when DOM is ready
document.addEventListener('DOMContentLoaded', function() {
    // Initialize the agent manager
    window.agentManager = new AgentManager();
    
    // Initialize the agents list DataTable
    KTAgentsList.init();
    
    // Make agents table globally accessible
    window.agentsTable = KTAgentsList;
    
    // Initialize Select2 dropdowns
    if ($.fn.select2) {
        $('#kt_modal_invite_agent select[data-control="select2"]').each(function() {
            $(this).select2({
                dropdownParent: $('#kt_modal_invite_agent'),
                placeholder: $(this).data('placeholder') || 'Select option',
                allowClear: true
            });
        });
    }
});
