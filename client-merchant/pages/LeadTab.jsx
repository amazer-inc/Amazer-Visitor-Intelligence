import React, { useState, useEffect, useCallback } from 'react';
import { buildAmazerApiUrl } from '../utils/apiUrl';
import {
  Users,
  Search,
  Clock,
  Mail,
  Phone,
  MapPin,
  Eye,
  X,
  ChevronLeft,
  ChevronRight,
  Calendar,
  ExternalLink,
  Lock,
  Building2,
} from 'lucide-react';

function formatDurationHuman(seconds) {
  const s = Math.max(0, parseInt(seconds, 10) || 0);
  const hrs = Math.floor(s / 3600);
  const mins = Math.floor((s % 3600) / 60);
  const rem = s % 60;
  if (hrs > 0) return `${hrs}h ${mins}m ${rem}s`;
  if (mins > 0) return `${mins}m ${rem}s`;
  return `${rem}s`;
}

function formatDateTime(val) {
  if (!val) return 'Not Available';
  try {
    const d = new Date(val);
    if (isNaN(d.getTime())) return 'Not Available';
    return d.toLocaleString('en-US', {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit',
    });
  } catch (e) {
    return 'Not Available';
  }
}

export default function LeadTab({ wpSettings = {}, planMeta = {}, onOpenUpgrade }) {
  const [leads, setLeads] = useState([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [searchInput, setSearchInput] = useState('');
  const [debouncedSearch, setDebouncedSearch] = useState('');
  const [fromDate, setFromDate] = useState('');
  const [toDate, setToDate] = useState('');
  const [sortBy, setSortBy] = useState('recent'); // 'recent' | 'hits' | 'duration'
  const [page, setPage] = useState(1);
  const [pagination, setPagination] = useState({ page: 1, limit: 15, total: 0, total_pages: 1 });
  const [leadPlanMeta, setLeadPlanMeta] = useState({});

  // View More Modal State & Client-side History Cache
  const [selectedLead, setSelectedLead] = useState(null);
  const [historyCache, setHistoryCache] = useState({});
  const [historyLoading, setHistoryLoading] = useState(false);
  const [historyError, setHistoryError] = useState('');

  useEffect(() => {
    const t = setTimeout(() => {
      setDebouncedSearch(searchInput.trim());
      setPage(1);
    }, 250);
    return () => clearTimeout(t);
  }, [searchInput]);

  const fetchLeads = useCallback(async () => {
    if (!wpSettings?.apiUrl || !wpSettings?.storeUrl) {
      setLeads([]);
      return;
    }
    setLoading(true);
    setError('');
    try {
      const headers = {};
      if (wpSettings.storeApiKey) headers['x-store-key'] = wpSettings.storeApiKey;
      const params = new URLSearchParams({
        storeUrl: wpSettings.storeUrl,
        page: String(page),
        limit: '15',
        search: debouncedSearch,
        fromDate,
        toDate,
        sortBy,
      });
      const res = await fetch(
        buildAmazerApiUrl(wpSettings.apiUrl, `/api/v1/analytics/leads?${params.toString()}`),
        { headers }
      );
      if (res.status === 404) {
        setLeads([]);
        return;
      }
      const rawText = await res.text();
      let data = {};
      try {
        data = rawText ? JSON.parse(rawText) : {};
      } catch (parseErr) {
        setLeads([]);
        return;
      }
      if (!res.ok) throw new Error(data.error || 'Failed to load leads');
      setLeads(Array.isArray(data.leads) ? data.leads : []);
      if (data.pagination) setPagination(data.pagination);
      if (data.plan_meta) setLeadPlanMeta(data.plan_meta);
    } catch (err) {
      setError(err.message || 'Could not load leads');
    } finally {
      setLoading(false);
    }
  }, [wpSettings?.apiUrl, wpSettings?.storeUrl, wpSettings?.storeApiKey, page, debouncedSearch, fromDate, toDate, sortBy]);

  useEffect(() => {
    fetchLeads();
  }, [fetchLeads]);

  const handleViewMore = async (lead) => {
    setSelectedLead(lead);
    setHistoryError('');
    const cacheKey = `${lead.matched_store_id}::${lead.visitor_key}`;
    if (historyCache[cacheKey]) {
      return;
    }
    setHistoryLoading(true);
    try {
      const headers = {};
      if (wpSettings.storeApiKey) headers['x-store-key'] = wpSettings.storeApiKey;
      const params = new URLSearchParams({
        storeUrl: wpSettings.storeUrl,
        visitorKey: lead.visitor_key || '',
      });
      const res = await fetch(
        buildAmazerApiUrl(
          wpSettings.apiUrl,
          `/api/v1/analytics/leads/${encodeURIComponent(lead.matched_store_id)}/history?${params.toString()}`
        ),
        { headers }
      );
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Failed to load visit history');
      setHistoryCache((prev) => ({ ...prev, [cacheKey]: Array.isArray(data.history) ? data.history : [] }));
    } catch (err) {
      setHistoryError(err.message || 'Could not load visit history');
    } finally {
      setHistoryLoading(false);
    }
  };

  useEffect(() => {
    if (!selectedLead) return;
    const onKeyDown = (e) => {
      if (e.key === 'Escape') setSelectedLead(null);
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [selectedLead]);

  const activeCacheKey = selectedLead ? `${selectedLead.matched_store_id}::${selectedLead.visitor_key}` : '';
  const activeHistory = activeCacheKey ? historyCache[activeCacheKey] || [] : [];

  return (
    <div className="space-y-5 w-full max-w-full overflow-hidden">
      {/* Header Banner */}
      <div className="bg-white border border-slate-200 rounded-2xl p-5 shadow-2xs flex items-center justify-between gap-4">
        <div className="flex items-start gap-3">
          <span className="p-2.5 bg-indigo-50 text-indigo-600 rounded-xl shrink-0">
            <Users className="w-5 h-5" />
          </span>
          <div>
            <h2 className="text-base font-bold text-slate-900">Leads — Identified Visitor Consolidation</h2>
            <p className="text-xs text-slate-500 mt-0.5">
              Aggregated visit history and contact details for legitimately identified visitors on your website.
            </p>
          </div>
        </div>
      </div>

      {leadPlanMeta?.limit_reached && (
        <div className="bg-amber-50 border border-amber-200 rounded-2xl p-4 text-xs text-amber-900 flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-center gap-2">
            <Lock className="w-4 h-4 text-amber-600 shrink-0" />
            <span>
              <strong>Free Plan Limit:</strong> Showing {leadPlanMeta.unlocked_count} of {leadPlanMeta.total_eligible} identified leads. Upgrade to Premium for unlimited Leads access.
            </span>
          </div>
          {onOpenUpgrade && (
            <button
              type="button"
              onClick={onOpenUpgrade}
              className="px-3 py-1.5 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-bold text-xs cursor-pointer"
            >
              Upgrade to Premium
            </button>
          )}
        </div>
      )}

      {error && (
        <div className="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-700 text-xs">{error}</div>
      )}

      {/* Lead Table */}
      <div className="bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden">
        {/* Search Bar + Date & Sort Filters Row */}
        <div className="px-4 py-3 border-b border-slate-200 bg-white flex flex-col lg:flex-row lg:items-center justify-between gap-3 text-xs">
          <div className="relative w-full lg:w-72">
            <Search className="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
            <input
              type="text"
              value={searchInput}
              onChange={(e) => setSearchInput(e.target.value)}
              placeholder="Search IP, email, phone, address..."
              className="w-full pl-8 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-800 placeholder-slate-400 focus:outline-none focus:border-indigo-500 focus:bg-white"
            />
          </div>

          <div className="flex flex-wrap items-center gap-2.5">
          <div className="flex items-center gap-1.5 bg-slate-50 border border-slate-200 rounded-xl px-2.5 py-1.5 text-xs text-slate-700 shrink-0">
            <Calendar className="w-3.5 h-3.5 text-slate-400 shrink-0" />
            <span className="text-slate-500 font-medium">From:</span>
            <input
              type="date"
              value={fromDate}
              onChange={(e) => { setFromDate(e.target.value); setPage(1); }}
              className="bg-transparent border-none text-xs text-slate-800 focus:outline-none p-0 cursor-pointer"
              aria-label="Filter from date"
            />
            <span className="text-slate-400 font-medium ml-1">To:</span>
            <input
              type="date"
              value={toDate}
              onChange={(e) => { setToDate(e.target.value); setPage(1); }}
              className="bg-transparent border-none text-xs text-slate-800 focus:outline-none p-0 cursor-pointer"
              aria-label="Filter to date"
            />
            {(fromDate || toDate) && (
              <button
                type="button"
                onClick={() => { setFromDate(''); setToDate(''); setPage(1); }}
                className="ml-1 text-slate-400 hover:text-slate-700 cursor-pointer"
                title="Clear date filter"
              >
                <X className="w-3.5 h-3.5" />
              </button>
            )}
          </div>

          <div className="flex items-center gap-2 bg-slate-50 border border-slate-200 rounded-xl px-3 py-1.5 text-xs text-slate-700 shrink-0 min-w-[200px]">
            <span className="text-slate-500 font-medium shrink-0">Filter:</span>
            <select
              value={sortBy}
              onChange={(e) => { setSortBy(e.target.value); setPage(1); }}
              className="bg-transparent border-none text-xs font-semibold text-slate-800 focus:outline-none cursor-pointer w-full min-w-[130px] pr-6"
              aria-label="Sort leads"
            >
              <option value="recent">Recent View</option>
              <option value="hits">High Hits</option>
              <option value="duration">Duration</option>
            </select>
          </div>
          </div>
        </div>

        <div className="overflow-x-auto overflow-y-auto max-h-[62vh]">
          <table className="w-full text-left border-collapse text-xs">
            <thead className="sticky top-0 z-10 bg-slate-50 shadow-[0_1px_0_0_#e2e8f0]">
              <tr className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase tracking-wider font-semibold">
                <th className="py-3 px-4 bg-slate-50 whitespace-nowrap">S.No</th>
                <th className="py-3 px-4 bg-slate-50 whitespace-nowrap">Visitors</th>
                <th className="py-3 px-4 bg-slate-50 whitespace-nowrap">Total Visits</th>
                <th className="py-3 px-4 bg-slate-50 whitespace-nowrap">Overall Duration</th>
                <th className="py-3 px-4 bg-slate-50 whitespace-nowrap">Last Visit</th>
                <th className="py-3 px-4 bg-slate-50 whitespace-nowrap">Email</th>
                <th className="py-3 px-4 bg-slate-50 whitespace-nowrap">Contact Number</th>
                <th className="py-3 px-4 bg-slate-50 whitespace-nowrap">Address</th>
                <th className="py-3 px-4 bg-slate-50 text-right whitespace-nowrap">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 text-slate-700">
              {loading ? (
                <tr>
                  <td colSpan={9} className="text-center py-12 text-slate-400">
                    Loading identified leads...
                  </td>
                </tr>
              ) : leads.length === 0 ? (
                <tr>
                  <td colSpan={9} className="text-center py-12 text-slate-400">
                    No eligible identified visitors recorded yet for this website.
                  </td>
                </tr>
              ) : (
                leads.map((lead, idx) => (
                  <tr key={`${lead.matched_store_id}_${lead.visitor_key}`} className="hover:bg-slate-50/80 transition">
                    <td className="py-3 px-4 font-mono text-slate-500 whitespace-nowrap">
                      {((pagination.page || 1) - 1) * (pagination.limit || 15) + idx + 1}
                    </td>
                    <td className="py-3 px-4 whitespace-nowrap">
                      <div className="font-mono font-bold text-slate-900">{lead.masked_ip}</div>
                      <div className="text-[11px] text-slate-500 truncate max-w-[160px]" title={lead.company_name}>
                        {lead.company_name}
                      </div>
                    </td>
                    <td className="py-3 px-4 font-bold text-slate-900 whitespace-nowrap">{lead.total_visits}</td>
                    <td className="py-3 px-4 whitespace-nowrap font-semibold text-indigo-700">
                      {formatDurationHuman(lead.overall_duration_seconds)}
                    </td>
                    <td className="py-3 px-4 whitespace-nowrap text-slate-600">{formatDateTime(lead.last_visit_at)}</td>
                    <td className="py-3 px-4 text-slate-700 max-w-[180px] truncate" title={lead.email || 'Not Available'}>
                      {lead.email || <span className="text-slate-400">Not Available</span>}
                    </td>
                    <td className="py-3 px-4 whitespace-nowrap text-slate-700">
                      {lead.contact_number || <span className="text-slate-400">Not Available</span>}
                    </td>
                    <td className="py-3 px-4 text-slate-700 max-w-[200px] truncate" title={lead.address || 'Not Available'}>
                      {lead.address || <span className="text-slate-400">Not Available</span>}
                    </td>
                    <td className="py-3 px-4 text-right whitespace-nowrap">
                      <button
                        type="button"
                        onClick={() => handleViewMore(lead)}
                        className="px-3 py-1.5 rounded-xl bg-indigo-50 hover:bg-indigo-100 text-indigo-700 font-bold text-[11px] inline-flex items-center gap-1.5 cursor-pointer transition"
                      >
                        <Eye className="w-3.5 h-3.5" />
                        <span>View More</span>
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>

        {/* Pagination */}
        <div className="px-4 py-3 bg-slate-50 border-t border-slate-200 flex items-center justify-between text-xs text-slate-600">
          <span>
            Page {pagination.page || 1} of {pagination.total_pages || 1} ({pagination.total || 0} leads)
          </span>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={() => setPage((p) => Math.max(1, p - 1))}
              disabled={(pagination.page || 1) <= 1}
              className="p-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 disabled:opacity-40 cursor-pointer"
            >
              <ChevronLeft className="w-4 h-4" />
            </button>
            <button
              type="button"
              onClick={() => setPage((p) => Math.min(pagination.total_pages || 1, p + 1))}
              disabled={(pagination.page || 1) >= (pagination.total_pages || 1)}
              className="p-1.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 disabled:opacity-40 cursor-pointer"
            >
              <ChevronRight className="w-4 h-4" />
            </button>
          </div>
        </div>
      </div>

      {/* Centered View More Modal */}
      {selectedLead && (
        <div
          className="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4"
          onClick={() => setSelectedLead(null)}
        >
          <div
            className="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-3xl max-h-[85vh] flex flex-col overflow-hidden"
            onClick={(e) => e.stopPropagation()}
          >
            {/* Modal Header */}
            <div className="px-6 py-4 border-b border-slate-200 bg-slate-50 flex items-center justify-between gap-4 shrink-0">
              <div className="min-w-0">
                <div className="flex items-center gap-2 flex-wrap">
                  <Building2 className="w-4 h-4 text-indigo-600 shrink-0" />
                  <h3 className="text-base font-bold text-slate-900 truncate">{selectedLead.company_name}</h3>
                  <span className="font-mono text-xs px-2 py-0.5 rounded-full bg-indigo-100 text-indigo-800 font-bold">
                    {selectedLead.masked_ip}
                  </span>
                </div>
                <p className="text-xs text-slate-500 mt-0.5">Consolidated visitor profile and complete visit history</p>
              </div>
              <button
                type="button"
                onClick={() => setSelectedLead(null)}
                className="p-1.5 rounded-xl bg-white border border-slate-200 text-slate-500 hover:text-slate-800 hover:bg-slate-100 cursor-pointer shrink-0"
                aria-label="Close modal"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            {/* Modal Scrollable Body */}
            <div className="p-6 overflow-y-auto space-y-6 text-xs">
              {/* Visitor Information Grid */}
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <div className="p-3 rounded-xl bg-slate-50 border border-slate-200">
                  <div className="text-[11px] text-slate-500 font-semibold">Total Visits</div>
                  <div className="text-lg font-black text-slate-900 mt-0.5">{selectedLead.total_visits}</div>
                </div>
                <div className="p-3 rounded-xl bg-indigo-50/70 border border-indigo-200">
                  <div className="text-[11px] text-indigo-700 font-semibold">Overall Duration</div>
                  <div className="text-lg font-black text-indigo-700 mt-0.5">
                    {formatDurationHuman(selectedLead.overall_duration_seconds)}
                  </div>
                </div>
                <div className="p-3 rounded-xl bg-slate-50 border border-slate-200">
                  <div className="text-[11px] text-slate-500 font-semibold">First Visit</div>
                  <div className="font-semibold text-slate-800 mt-1">{formatDateTime(selectedLead.first_visit_at)}</div>
                </div>
                <div className="p-3 rounded-xl bg-slate-50 border border-slate-200">
                  <div className="text-[11px] text-slate-500 font-semibold">Last Visit</div>
                  <div className="font-semibold text-slate-800 mt-1">{formatDateTime(selectedLead.last_visit_at)}</div>
                </div>
              </div>

              <div className="grid grid-cols-1 md:grid-cols-3 gap-3 p-4 rounded-xl bg-slate-50 border border-slate-200">
                <div className="flex items-start gap-2">
                  <Mail className="w-4 h-4 text-slate-400 shrink-0 mt-0.5" />
                  <div className="min-w-0">
                    <div className="text-[11px] text-slate-500 font-semibold">Email</div>
                    <div className="font-medium text-slate-800 break-all">
                      {selectedLead.email || 'Not Available'}
                    </div>
                  </div>
                </div>
                <div className="flex items-start gap-2">
                  <Phone className="w-4 h-4 text-slate-400 shrink-0 mt-0.5" />
                  <div className="min-w-0">
                    <div className="text-[11px] text-slate-500 font-semibold">Contact Number</div>
                    <div className="font-medium text-slate-800">
                      {selectedLead.contact_number || 'Not Available'}
                    </div>
                  </div>
                </div>
                <div className="flex items-start gap-2">
                  <MapPin className="w-4 h-4 text-slate-400 shrink-0 mt-0.5" />
                  <div className="min-w-0">
                    <div className="text-[11px] text-slate-500 font-semibold">Address</div>
                    <div className="font-medium text-slate-800">
                      {selectedLead.address || 'Not Available'}
                    </div>
                  </div>
                </div>
              </div>

              {/* Visit History Table */}
              <div className="space-y-2">
                <h4 className="text-xs font-bold uppercase tracking-wider text-slate-700 flex items-center gap-1.5">
                  <Clock className="w-3.5 h-3.5 text-indigo-600" />
                  <span>Visit History (Newest First)</span>
                </h4>

                {historyError && (
                  <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700">{historyError}</div>
                )}

                <div className="border border-slate-200 rounded-xl overflow-x-auto">
                  <table className="w-full text-left border-collapse text-xs">
                    <thead>
                      <tr className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase tracking-wider font-semibold">
                        <th className="py-2.5 px-4">Date & Time</th>
                        <th className="py-2.5 px-4">Page URL</th>
                        <th className="py-2.5 px-4">Duration</th>
                        <th className="py-2.5 px-4">Engagement</th>
                        <th className="py-2.5 px-4">Referrer</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 text-slate-700">
                      {historyLoading ? (
                        <tr>
                          <td colSpan={5} className="text-center py-8 text-slate-400">
                            Loading visit history...
                          </td>
                        </tr>
                      ) : activeHistory.length === 0 ? (
                        <tr>
                          <td colSpan={5} className="text-center py-8 text-slate-400">
                            No visit history records available.
                          </td>
                        </tr>
                      ) : (
                        activeHistory.map((h) => (
                          <tr key={h.id} className="hover:bg-slate-50">
                            <td className="py-2.5 px-4 whitespace-nowrap text-slate-600">
                              {formatDateTime(h.visited_at)}
                            </td>
                            <td className="py-2.5 px-4 font-mono text-indigo-700 break-all">{h.page_url}</td>
                            <td className="py-2.5 px-4 whitespace-nowrap font-semibold text-slate-900">
                              {formatDurationHuman(h.duration_seconds)}
                            </td>
                            <td className="py-2.5 px-4 whitespace-nowrap">
                              <span
                                className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${
                                  h.tracking_status === 'measured'
                                    ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                                    : 'bg-amber-50 text-amber-700 border border-amber-200'
                                }`}
                              >
                                {h.tracking_status || 'estimated'}
                              </span>
                            </td>
                            <td className="py-2.5 px-4 text-slate-500 max-w-[160px] truncate" title={h.referrer}>
                              {h.referrer || 'Direct Navigation'}
                            </td>
                          </tr>
                        ))
                      )}
                    </tbody>
                  </table>
                </div>
              </div>
            </div>

            {/* Modal Footer */}
            <div className="px-6 py-3 border-t border-slate-200 bg-slate-50 flex justify-end shrink-0">
              <button
                type="button"
                onClick={() => setSelectedLead(null)}
                className="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold cursor-pointer"
              >
                Close
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
