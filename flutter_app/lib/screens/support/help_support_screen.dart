import 'dart:io';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import '../../core/api/api_client.dart';
import '../../core/constants/api_constants.dart';
import '../../core/constants/app_colors.dart';

class HelpSupportScreen extends StatefulWidget {
  const HelpSupportScreen({super.key});

  @override
  State<HelpSupportScreen> createState() => _HelpSupportScreenState();
}

class _HelpSupportScreenState extends State<HelpSupportScreen> with SingleTickerProviderStateMixin {
  late final TabController _tabController;
  final _formKey = GlobalKey<FormState>();
  final _subjectCtrl = TextEditingController();
  final _refCtrl = TextEditingController();
  final _descCtrl = TextEditingController();
  final ImagePicker _picker = ImagePicker();

  String _serviceType = 'ride';
  String _category = 'Ride Issue';
  XFile? _evidencePhoto;
  bool _isSubmitting = false;

  bool _isLoadingTickets = false;
  List<Map<String, dynamic>> _tickets = [];

  static const List<Map<String, String>> _categories = [
    {'label': 'Ride Issue', 'service_type': 'ride'},
    {'label': 'Payment / Refund Claim', 'service_type': 'payment'},
    {'label': 'Driver Conduct / Safety', 'service_type': 'safety'},
    {'label': 'Package Delivery Issue', 'service_type': 'delivery'},
    {'label': 'App Bug / Technical Challenge', 'service_type': 'account'},
    {'label': 'General Feedback / Question', 'service_type': 'feedback'},
  ];

  @override
  void initState() {
    super.initState();
    _tabController = TabController(length: 3, vsync: this);
    _fetchTickets();
  }

  @override
  void dispose() {
    _tabController.dispose();
    _subjectCtrl.dispose();
    _refCtrl.dispose();
    _descCtrl.dispose();
    super.dispose();
  }

  Future<void> _fetchTickets() async {
    setState(() => _isLoadingTickets = true);
    try {
      final res = await ApiClient().dio.get(ApiConstants.supportTickets);
      if (res.statusCode == 200 && res.data is Map && res.data['success'] == true) {
        final raw = res.data['tickets'] ?? res.data['disputes'] ?? [];
        if (raw is List) {
          setState(() {
            _tickets = raw.map((e) => Map<String, dynamic>.from(e as Map)).toList();
          });
        }
      }
    } catch (e) {
      debugPrint('Error loading rider support tickets: $e');
    } finally {
      if (mounted) setState(() => _isLoadingTickets = false);
    }
  }

  Future<void> _pickEvidence() async {
    try {
      final file = await _picker.pickImage(source: ImageSource.gallery, imageQuality: 80, maxWidth: 1600);
      if (file != null && mounted) {
        setState(() => _evidencePhoto = file);
      }
    } catch (e) {
      debugPrint('Image pick error: $e');
    }
  }

  Future<void> _submitSupportTicket() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() => _isSubmitting = true);

    try {
      final Map<String, dynamic> fields = {
        'service_type': _serviceType,
        'category': _category,
        'subject': _subjectCtrl.text.trim().isNotEmpty ? _subjectCtrl.text.trim() : _category,
        'description': _descCtrl.text.trim(),
        'reporter_role': 'rider',
      };
      if (_refCtrl.text.trim().isNotEmpty) {
        fields['booking_reference'] = _refCtrl.text.trim();
      }
      if (_evidencePhoto != null) {
        fields['evidence_photo'] = await MultipartFile.fromFile(
          _evidencePhoto!.path,
          filename: _evidencePhoto!.name,
        );
      }

      final res = await ApiClient().dio.post(
        ApiConstants.supportTickets,
        data: FormData.fromMap(fields),
      );

      if ((res.statusCode == 200 || res.statusCode == 201) && res.data is Map && res.data['success'] == true) {
        final msg = res.data['message']?.toString() ?? 'Your support request has been submitted.';
        _subjectCtrl.clear();
        _refCtrl.clear();
        _descCtrl.clear();
        setState(() => _evidencePhoto = null);
        await _fetchTickets();
        if (!mounted) return;
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(msg), backgroundColor: AppColors.success),
        );
        _tabController.animateTo(1);
      } else {
        throw Exception(res.data is Map ? (res.data['message'] ?? 'Submission failed') : 'Submission failed');
      }
    } on DioException catch (e) {
      final msg = (e.response?.data is Map && e.response?.data['message'] != null)
          ? e.response!.data['message'].toString()
          : 'Could not submit your request. Please try again.';
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(msg), backgroundColor: AppColors.danger),
        );
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('Could not submit your request. Please try again.'), backgroundColor: AppColors.danger),
        );
      }
    } finally {
      if (mounted) setState(() => _isSubmitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.backgroundDark,
      appBar: AppBar(
        backgroundColor: AppColors.surfaceDark,
        elevation: 0,
        leading: IconButton(
          icon: const Icon(Icons.arrow_back_ios_new_rounded, color: AppColors.textLight, size: 20),
          onPressed: () => Navigator.pop(context),
        ),
        title: const Text(
          'Help & Support',
          style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 18),
        ),
        bottom: TabBar(
          controller: _tabController,
          indicatorColor: AppColors.primary,
          labelColor: AppColors.primary,
          unselectedLabelColor: AppColors.textMuted,
          labelStyle: const TextStyle(fontWeight: FontWeight.w800, fontSize: 12.5),
          tabs: [
            const Tab(text: 'Submit Issue'),
            Tab(text: 'My Tickets (${_tickets.length})'),
            const Tab(text: 'FAQ'),
          ],
        ),
      ),
      body: TabBarView(
        controller: _tabController,
        children: [
          _buildSubmitTab(),
          _buildTicketsTab(),
          _buildFaqTab(),
        ],
      ),
    );
  }

  Widget _buildSubmitTab() {
    return SingleChildScrollView(
      padding: const EdgeInsets.all(20),
      child: Form(
        key: _formKey,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _buildBanner(),
            const SizedBox(height: 20),
            const Text(
              'Submit a Challenge, Question, or Feedback',
              style: TextStyle(color: AppColors.textLight, fontSize: 16, fontWeight: FontWeight.w800),
            ),
            const SizedBox(height: 4),
            const Text(
              'Your submission goes directly to our Support & Disputes team for review and resolution.',
              style: TextStyle(color: AppColors.textMuted, fontSize: 12.5),
            ),
            const SizedBox(height: 16),

            // Category Dropdown
            const Text('Category', style: TextStyle(color: AppColors.textLight, fontSize: 12.5, fontWeight: FontWeight.w700)),
            const SizedBox(height: 6),
            DropdownButtonFormField<String>(
              value: _category,
              dropdownColor: AppColors.surfaceDark,
              style: const TextStyle(color: Colors.white, fontSize: 14, fontWeight: FontWeight.w600),
              decoration: _inputDecoration('Select category'),
              items: _categories
                  .map((c) => DropdownMenuItem<String>(value: c['label'], child: Text(c['label']!)))
                  .toList(),
              onChanged: (val) {
                if (val == null) return;
                final match = _categories.firstWhere((c) => c['label'] == val, orElse: () => _categories.first);
                setState(() {
                  _category = val;
                  _serviceType = match['service_type'] ?? 'other';
                });
              },
            ),
            const SizedBox(height: 14),

            // Subject
            const Text('Subject', style: TextStyle(color: AppColors.textLight, fontSize: 12.5, fontWeight: FontWeight.w700)),
            const SizedBox(height: 6),
            TextFormField(
              controller: _subjectCtrl,
              style: const TextStyle(color: Colors.white, fontSize: 14),
              decoration: _inputDecoration('Brief summary of your issue or feedback'),
              validator: (v) => (v == null || v.trim().length < 3) ? 'Please enter a short subject' : null,
            ),
            const SizedBox(height: 14),

            // Optional Trip / Booking Reference
            const Text('Trip / Receipt Reference (Optional)', style: TextStyle(color: AppColors.textLight, fontSize: 12.5, fontWeight: FontWeight.w700)),
            const SizedBox(height: 6),
            TextFormField(
              controller: _refCtrl,
              style: const TextStyle(color: Colors.white, fontSize: 14),
              decoration: _inputDecoration('e.g. REC-XXXX or #RIDE-123'),
            ),
            const SizedBox(height: 14),

            // Details
            const Text('Details', style: TextStyle(color: AppColors.textLight, fontSize: 12.5, fontWeight: FontWeight.w700)),
            const SizedBox(height: 6),
            TextFormField(
              controller: _descCtrl,
              maxLines: 5,
              style: const TextStyle(color: Colors.white, fontSize: 14),
              decoration: _inputDecoration('Describe your challenge, question, or feedback in detail...'),
              validator: (v) => (v == null || v.trim().length < 10) ? 'Please provide at least 10 characters of detail' : null,
            ),
            const SizedBox(height: 14),

            // Optional Screenshot / Photo Attachment
            OutlinedButton.icon(
              onPressed: _pickEvidence,
              style: OutlinedButton.styleFrom(
                foregroundColor: AppColors.primary,
                side: BorderSide(color: AppColors.primary.withOpacity(0.45)),
                padding: const EdgeInsets.symmetric(vertical: 12, horizontal: 14),
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
              ),
              icon: const Icon(Icons.add_a_photo_rounded, size: 18),
              label: Text(
                _evidencePhoto != null ? 'Screenshot Attached (${_evidencePhoto!.name})' : 'Attach Screenshot / Photo (Optional)',
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
              ),
            ),
            if (_evidencePhoto != null) ...[
              const SizedBox(height: 10),
              Stack(
                children: [
                  ClipRRect(
                    borderRadius: BorderRadius.circular(12),
                    child: Image.file(File(_evidencePhoto!.path), height: 140, width: double.infinity, fit: BoxFit.cover),
                  ),
                  Positioned(
                    top: 6,
                    right: 6,
                    child: GestureDetector(
                      onTap: () => setState(() => _evidencePhoto = null),
                      child: Container(
                        padding: const EdgeInsets.all(6),
                        decoration: const BoxDecoration(color: Colors.black87, shape: BoxShape.circle),
                        child: const Icon(Icons.close, color: Colors.white, size: 16),
                      ),
                    ),
                  ),
                ],
              ),
            ],
            const SizedBox(height: 20),

            SizedBox(
              height: 52,
              child: ElevatedButton.icon(
                onPressed: _isSubmitting ? null : _submitSupportTicket,
                style: ElevatedButton.styleFrom(
                  backgroundColor: AppColors.primary,
                  foregroundColor: Colors.black,
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                ),
                icon: _isSubmitting
                    ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.black))
                    : const Icon(Icons.send_rounded, size: 18),
                label: Text(
                  _isSubmitting ? 'Submitting...' : 'Submit to Support Team',
                  style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 15),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildTicketsTab() {
    return RefreshIndicator(
      color: AppColors.primary,
      onRefresh: _fetchTickets,
      child: _isLoadingTickets && _tickets.isEmpty
          ? const Center(child: CircularProgressIndicator(color: AppColors.primary))
          : _tickets.isEmpty
              ? ListView(
                  padding: const EdgeInsets.all(32),
                  children: const [
                    SizedBox(height: 60),
                    Icon(Icons.inbox_rounded, color: AppColors.textMuted, size: 54),
                    SizedBox(height: 12),
                    Text(
                      'No support submissions yet',
                      textAlign: TextAlign.center,
                      style: TextStyle(color: AppColors.textLight, fontSize: 16, fontWeight: FontWeight.bold),
                    ),
                    SizedBox(height: 6),
                    Text(
                      'Any issue, question, or feedback you submit will appear here with live status updates.',
                      textAlign: TextAlign.center,
                      style: TextStyle(color: AppColors.textMuted, fontSize: 13),
                    ),
                  ],
                )
              : ListView.builder(
                  padding: const EdgeInsets.all(16),
                  itemCount: _tickets.length,
                  itemBuilder: (context, idx) {
                    final t = _tickets[idx];
                    final status = (t['status'] ?? 'submitted').toString().toLowerCase();
                    final statusColor = status == 'resolved'
                        ? AppColors.success
                        : (status == 'rejected'
                            ? AppColors.danger
                            : (status == 'under_review' ? AppColors.info : AppColors.warning));
                    return Container(
                      margin: const EdgeInsets.only(bottom: 12),
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: AppColors.surfaceDark,
                        borderRadius: BorderRadius.circular(16),
                        border: Border.all(color: Colors.white.withOpacity(0.08)),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            mainAxisAlignment: MainAxisAlignment.spaceBetween,
                            children: [
                              Text(
                                t['dispute_code']?.toString() ?? 'TICKET',
                                style: const TextStyle(color: AppColors.primary, fontWeight: FontWeight.w900, fontSize: 12.5),
                              ),
                              Container(
                                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                                decoration: BoxDecoration(
                                  color: statusColor.withOpacity(0.18),
                                  borderRadius: BorderRadius.circular(20),
                                ),
                                child: Text(
                                  status.replaceAll('_', ' ').toUpperCase(),
                                  style: TextStyle(color: statusColor, fontSize: 10.5, fontWeight: FontWeight.w800),
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(height: 8),
                          Text(
                            t['subject']?.toString() ?? t['category']?.toString() ?? 'Support Request',
                            style: const TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 15),
                          ),
                          const SizedBox(height: 4),
                          Text(
                            t['description']?.toString() ?? '',
                            style: const TextStyle(color: AppColors.textMuted, fontSize: 13, height: 1.4),
                          ),
                          if (t['admin_response'] != null && t['admin_response'].toString().trim().isNotEmpty) ...[
                            const SizedBox(height: 10),
                            Container(
                              padding: const EdgeInsets.all(10),
                              decoration: BoxDecoration(
                                color: AppColors.success.withOpacity(0.12),
                                borderRadius: BorderRadius.circular(10),
                                border: Border.all(color: AppColors.success.withOpacity(0.3)),
                              ),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  const Text('Support Team Reply:', style: TextStyle(color: AppColors.success, fontSize: 11.5, fontWeight: FontWeight.w800)),
                                  const SizedBox(height: 3),
                                  Text(t['admin_response'].toString(), style: const TextStyle(color: Colors.white, fontSize: 12.5)),
                                ],
                              ),
                            ),
                          ],
                          const SizedBox(height: 8),
                          Text(
                            'Submitted: ${t['created_at'] ?? ''}',
                            style: const TextStyle(color: Colors.white38, fontSize: 11),
                          ),
                        ],
                      ),
                    );
                  },
                ),
    );
  }

  Widget _buildFaqTab() {
    return ListView(
      padding: const EdgeInsets.all(20),
      children: [
        _buildBanner(),
        const SizedBox(height: 24),
        const Text('Frequently Asked Questions', style: TextStyle(color: AppColors.textLight, fontSize: 16, fontWeight: FontWeight.bold)),
        const SizedBox(height: 12),
        _buildFAQTile('How do fares work?', 'Fares are calculated based on base fare, distance traveled, and trip duration.'),
        _buildFAQTile('How do I contact my driver?', 'Once your ride request is accepted, you can chat, call, WhatsApp, or navigate directly with your driver.'),
        _buildFAQTile('Can I cancel a ride?', 'Yes, you can cancel a ride request before the trip starts. The assigned driver is notified immediately.'),
        _buildFAQTile('What safety features are available?', 'All trips include 4-digit PIN verification, live GPS tracking, and 24/7 emergency SOS support.'),
      ],
    );
  }

  Widget _buildBanner() {
    return Container(
      padding: const EdgeInsets.all(18),
      decoration: BoxDecoration(
        gradient: const LinearGradient(
          colors: [Color(0xFF0F172A), Color(0xFF1E293B)],
          begin: Alignment.topLeft,
          end: Alignment.bottomRight,
        ),
        borderRadius: BorderRadius.circular(20),
        border: Border.all(color: AppColors.primary.withOpacity(0.3)),
      ),
      child: Row(
        children: [
          Container(
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(
              color: AppColors.primary.withOpacity(0.2),
              shape: BoxShape.circle,
            ),
            child: const Icon(Icons.support_agent_rounded, color: AppColors.primary, size: 28),
          ),
          const SizedBox(width: 16),
          const Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  '24/7 Customer Support',
                  style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.bold, fontSize: 16),
                ),
                SizedBox(height: 2),
                Text(
                  'Our safety and support specialists are always here for you.',
                  style: TextStyle(color: AppColors.textMuted, fontSize: 12),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  InputDecoration _inputDecoration(String hint) {
    return InputDecoration(
      hintText: hint,
      hintStyle: const TextStyle(color: Colors.white38, fontSize: 13),
      filled: true,
      fillColor: AppColors.surfaceDark,
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
      border: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: Colors.white12)),
      enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: Colors.white12)),
      focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: AppColors.primary, width: 1.5)),
    );
  }

  Widget _buildFAQTile(String title, String answer) {
    return Container(
      margin: const EdgeInsets.only(bottom: 10),
      decoration: BoxDecoration(
        color: AppColors.surfaceDark,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: Colors.white.withOpacity(0.06)),
      ),
      child: ExpansionTile(
        title: Text(title, style: const TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w600, fontSize: 14)),
        iconColor: AppColors.primary,
        collapsedIconColor: AppColors.textMuted,
        children: [
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
            child: Text(answer, style: const TextStyle(color: AppColors.textMuted, fontSize: 13, height: 1.4)),
          ),
        ],
      ),
    );
  }
}
