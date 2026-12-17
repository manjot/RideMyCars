import 'dart:io';
import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:provider/provider.dart';
import '../../core/api/api_client.dart';
import '../../core/constants/api_constants.dart';
import '../../core/constants/app_colors.dart';
import '../../providers/driver_provider.dart';

class HelpSupportScreen extends StatefulWidget {
  const HelpSupportScreen({super.key});

  @override
  State<HelpSupportScreen> createState() => _HelpSupportScreenState();
}

class _HelpSupportScreenState extends State<HelpSupportScreen> with SingleTickerProviderStateMixin {
  late final TabController _tabController;
  final Dio _dio = ApiClient().dio;
  final ImagePicker _picker = ImagePicker();

  final _formKey = GlobalKey<FormState>();
  final _subjectCtrl = TextEditingController();
  final _bookingRefCtrl = TextEditingController();
  final _descCtrl = TextEditingController();

  String _serviceType = 'ride';
  String _category = 'trip_issue';
  XFile? _evidenceFile;
  bool _submitting = false;

  bool _loadingTickets = true;
  List<Map<String, dynamic>> _tickets = [];

  static const List<Map<String, String>> _serviceTypes = [
    {'value': 'ride', 'label': 'Ride Dispatch'},
    {'value': 'delivery', 'label': 'Package Delivery'},
    {'value': 'chauffeur', 'label': 'Chauffeur Hire'},
    {'value': 'payout', 'label': 'Wallet / Payout / Commission'},
    {'value': 'account', 'label': 'Verification / Account'},
    {'value': 'safety', 'label': 'Safety & Incident Report'},
  ];

  static const List<Map<String, String>> _categories = [
    {'value': 'trip_issue', 'label': 'Trip / Rider Issue'},
    {'value': 'payment_issue', 'label': 'Fare / Payout / Commission'},
    {'value': 'cancellation_dispute', 'label': 'Cancellation Dispute'},
    {'value': 'safety_concern', 'label': 'Safety / Emergency Concern'},
    {'value': 'vehicle_verification', 'label': 'Vehicle Category / Verification'},
    {'value': 'app_bug', 'label': 'Technical / App Bug'},
    {'value': 'other', 'label': 'Other Inquiry'},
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
    _bookingRefCtrl.dispose();
    _descCtrl.dispose();
    super.dispose();
  }

  Future<void> _fetchTickets() async {
    setState(() => _loadingTickets = true);
    try {
      final res = await _dio.get(ApiConstants.supportTickets);
      if (res.statusCode == 200 && res.data is Map) {
        final raw = res.data['tickets'] ?? res.data['data'] ?? [];
        if (raw is List && mounted) {
          setState(() {
            _tickets = raw.map((e) => Map<String, dynamic>.from(e as Map)).toList();
          });
        }
      }
    } catch (e) {
      debugPrint('Error loading driver support tickets: $e');
    } finally {
      if (mounted) setState(() => _loadingTickets = false);
    }
  }

  Future<void> _pickEvidence() async {
    try {
      final picked = await _picker.pickImage(source: ImageSource.gallery, imageQuality: 80, maxWidth: 1600);
      if (picked != null && mounted) {
        setState(() => _evidenceFile = picked);
      }
    } catch (e) {
      debugPrint('Evidence picker error: $e');
    }
  }

  Future<void> _submitTicket() async {
    if (!_formKey.currentState!.validate()) return;
    setState(() => _submitting = true);

    try {
      final driverProv = Provider.of<DriverProvider>(context, listen: false);
      final Map<String, dynamic> fields = {
        'service_type': _serviceType,
        'category': _category,
        'subject': _subjectCtrl.text.trim(),
        'description': _descCtrl.text.trim(),
        'reporter_role': driverProv.isChauffeur ? 'chauffeur' : 'driver',
        if (_bookingRefCtrl.text.trim().isNotEmpty) 'booking_reference': _bookingRefCtrl.text.trim(),
      };

      if (_evidenceFile != null) {
        if (kIsWeb) {
          final bytes = await _evidenceFile!.readAsBytes();
          fields['evidence_photo'] = MultipartFile.fromBytes(
            bytes,
            filename: _evidenceFile!.name.isNotEmpty ? _evidenceFile!.name : 'evidence.jpg',
          );
        } else {
          fields['evidence_photo'] = await MultipartFile.fromFile(
            _evidenceFile!.path,
            filename: _evidenceFile!.name.isNotEmpty ? _evidenceFile!.name : 'evidence.jpg',
          );
        }
      }

      final res = await _dio.post(ApiConstants.supportTickets, data: FormData.fromMap(fields));
      final ok = (res.statusCode == 200 || res.statusCode == 201) &&
          (res.data is Map && (res.data['success'] == true || res.data['ticket'] != null));

      if (!mounted) return;
      if (ok) {
        final code = res.data['ticket']?['dispute_code'] ?? res.data['dispute_code'] ?? '';
        _subjectCtrl.clear();
        _bookingRefCtrl.clear();
        _descCtrl.clear();
        setState(() => _evidenceFile = null);
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              code.toString().isNotEmpty
                  ? '✓ Ticket $code submitted! Our admin team has received your claim.'
                  : '✓ Support request submitted! Our admin team will respond shortly.',
            ),
            backgroundColor: AppColors.success,
            behavior: SnackBarBehavior.floating,
          ),
        );
        await _fetchTickets();
        _tabController.animateTo(1);
      } else {
        final msg = (res.data is Map ? res.data['message'] : null)?.toString() ?? 'Could not submit support ticket.';
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(msg), backgroundColor: AppColors.danger, behavior: SnackBarBehavior.floating),
        );
      }
    } on DioException catch (e) {
      if (!mounted) return;
      final msg = e.response?.data is Map
          ? (e.response!.data['message']?.toString() ?? 'Failed to submit support ticket.')
          : 'Network error while submitting ticket.';
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(msg), backgroundColor: AppColors.danger, behavior: SnackBarBehavior.floating),
      );
    } finally {
      if (mounted) setState(() => _submitting = false);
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
          'Driver Support & Safety',
          style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 18),
        ),
        bottom: TabBar(
          controller: _tabController,
          indicatorColor: AppColors.primary,
          indicatorWeight: 3,
          labelColor: AppColors.primary,
          unselectedLabelColor: AppColors.textMuted,
          labelStyle: const TextStyle(fontWeight: FontWeight.w800, fontSize: 13),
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
          _buildSubmitFormTab(),
          _buildTicketsTab(),
          _buildFaqTab(),
        ],
      ),
    );
  }

  Widget _buildSubmitFormTab() {
    return SingleChildScrollView(
      padding: const EdgeInsets.all(20),
      child: Form(
        key: _formKey,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Container(
              padding: const EdgeInsets.all(16),
              decoration: BoxDecoration(
                gradient: const LinearGradient(
                  colors: [Color(0xFF0F172A), Color(0xFF1E293B)],
                  begin: Alignment.topLeft,
                  end: Alignment.bottomRight,
                ),
                borderRadius: BorderRadius.circular(18),
                border: Border.all(color: AppColors.primary.withOpacity(0.35)),
              ),
              child: Row(
                children: [
                  Container(
                    padding: const EdgeInsets.all(10),
                    decoration: BoxDecoration(
                      color: AppColors.primary.withOpacity(0.18),
                      shape: BoxShape.circle,
                    ),
                    child: const Icon(Icons.support_agent_rounded, color: AppColors.primary, size: 24),
                  ),
                  const SizedBox(width: 14),
                  const Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'Submit a Driver Claim or Issue',
                          style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 15),
                        ),
                        SizedBox(height: 3),
                        Text(
                          'Your report goes directly to RideMyCars Admin Disputes & Claims with live status updates.',
                          style: TextStyle(color: AppColors.textMuted, fontSize: 12, height: 1.3),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 18),

            _buildFieldLabel('Service Area'),
            const SizedBox(height: 6),
            _buildDropdown(
              value: _serviceType,
              items: _serviceTypes,
              onChanged: (v) {
                if (v != null) setState(() => _serviceType = v);
              },
            ),
            const SizedBox(height: 14),

            _buildFieldLabel('Issue Category'),
            const SizedBox(height: 6),
            _buildDropdown(
              value: _category,
              items: _categories,
              onChanged: (v) {
                if (v != null) setState(() => _category = v);
              },
            ),
            const SizedBox(height: 14),

            _buildFieldLabel('Subject *'),
            const SizedBox(height: 6),
            TextFormField(
              controller: _subjectCtrl,
              style: const TextStyle(color: AppColors.textLight, fontSize: 14),
              decoration: _inputDecoration('Brief summary of the issue'),
              validator: (v) => (v == null || v.trim().length < 3) ? 'Please enter a brief subject.' : null,
            ),
            const SizedBox(height: 14),

            _buildFieldLabel('Trip / Booking Reference (Optional)'),
            const SizedBox(height: 6),
            TextFormField(
              controller: _bookingRefCtrl,
              style: const TextStyle(color: AppColors.textLight, fontSize: 14),
              decoration: _inputDecoration('e.g. REC-12345 or DEL-8891'),
            ),
            const SizedBox(height: 14),

            _buildFieldLabel('Describe What Happened *'),
            const SizedBox(height: 6),
            TextFormField(
              controller: _descCtrl,
              maxLines: 5,
              style: const TextStyle(color: AppColors.textLight, fontSize: 14),
              decoration: _inputDecoration('Include date, rider name, fare details, or safety info...'),
              validator: (v) => (v == null || v.trim().length < 10)
                  ? 'Please provide at least 10 characters of detail.'
                  : null,
            ),
            const SizedBox(height: 16),

            // Optional Screenshot / Photo Evidence
            Container(
              padding: const EdgeInsets.all(14),
              decoration: BoxDecoration(
                color: AppColors.surfaceDark,
                borderRadius: BorderRadius.circular(14),
                border: Border.all(color: Colors.white12),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      const Icon(Icons.attach_file_rounded, color: AppColors.primary, size: 18),
                      const SizedBox(width: 8),
                      const Expanded(
                        child: Text(
                          'Attach Photo / Screenshot (Optional)',
                          style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w700, fontSize: 13),
                        ),
                      ),
                      if (_evidenceFile != null)
                        GestureDetector(
                          onTap: () => setState(() => _evidenceFile = null),
                          child: const Text('Remove', style: TextStyle(color: AppColors.danger, fontSize: 12, fontWeight: FontWeight.bold)),
                        ),
                    ],
                  ),
                  const SizedBox(height: 10),
                  if (_evidenceFile != null)
                    ClipRRect(
                      borderRadius: BorderRadius.circular(10),
                      child: SizedBox(
                        height: 120,
                        child: kIsWeb
                            ? Image.network(_evidenceFile!.path, fit: BoxFit.cover)
                            : Image.file(File(_evidenceFile!.path), fit: BoxFit.cover),
                      ),
                    )
                  else
                    OutlinedButton.icon(
                      onPressed: _pickEvidence,
                      icon: const Icon(Icons.add_photo_alternate_outlined, size: 18),
                      label: const Text('Choose Photo from Gallery'),
                      style: OutlinedButton.styleFrom(
                        foregroundColor: AppColors.primary,
                        side: BorderSide(color: AppColors.primary.withOpacity(0.5)),
                        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                      ),
                    ),
                ],
              ),
            ),
            const SizedBox(height: 22),

            SizedBox(
              height: 52,
              child: ElevatedButton.icon(
                onPressed: _submitting ? null : _submitTicket,
                style: ElevatedButton.styleFrom(
                  backgroundColor: AppColors.primary,
                  foregroundColor: AppColors.backgroundDark,
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                ),
                icon: _submitting
                    ? const SizedBox(
                        width: 18,
                        height: 18,
                        child: CircularProgressIndicator(strokeWidth: 2.2, color: AppColors.backgroundDark),
                      )
                    : const Icon(Icons.send_rounded, size: 18),
                label: Text(
                  _submitting ? 'Submitting...' : 'Submit Support Request',
                  style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 15),
                ),
              ),
            ),
            const SizedBox(height: 24),
          ],
        ),
      ),
    );
  }

  Widget _buildTicketsTab() {
    if (_loadingTickets) {
      return const Center(child: CircularProgressIndicator(color: AppColors.primary));
    }
    if (_tickets.isEmpty) {
      return RefreshIndicator(
        color: AppColors.primary,
        onRefresh: _fetchTickets,
        child: ListView(
          padding: const EdgeInsets.all(32),
          children: [
            const SizedBox(height: 60),
            Icon(Icons.inbox_rounded, size: 54, color: AppColors.textMuted.withOpacity(0.5)),
            const SizedBox(height: 14),
            const Text(
              'No Support Tickets Yet',
              textAlign: TextAlign.center,
              style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 16),
            ),
            const SizedBox(height: 6),
            const Text(
              'Any issues or claims you submit will appear here along with responses from RideMyCars Support.',
              textAlign: TextAlign.center,
              style: TextStyle(color: AppColors.textMuted, fontSize: 13),
            ),
          ],
        ),
      );
    }

    return RefreshIndicator(
      color: AppColors.primary,
      onRefresh: _fetchTickets,
      child: ListView.builder(
        padding: const EdgeInsets.all(16),
        itemCount: _tickets.length,
        itemBuilder: (context, index) {
          final t = _tickets[index];
          final code = (t['dispute_code'] ?? '#${t['id']}').toString();
          final status = (t['status'] ?? 'open').toString().toLowerCase();
          final subject = (t['subject'] ?? t['category'] ?? 'Support Claim').toString();
          final desc = (t['description'] ?? '').toString();
          final adminResp = (t['admin_response'] ?? t['resolution_notes'] ?? '').toString().trim();
          final created = (t['created_at'] ?? '').toString();

          Color statusColor = AppColors.warning;
          if (status == 'resolved' || status == 'closed') {
            statusColor = AppColors.success;
          } else if (status == 'rejected') {
            statusColor = AppColors.danger;
          } else if (status == 'investigating' || status == 'in_review') {
            statusColor = AppColors.info;
          }

          return Container(
            margin: const EdgeInsets.only(bottom: 12),
            padding: const EdgeInsets.all(16),
            decoration: BoxDecoration(
              color: AppColors.surfaceDark,
              borderRadius: BorderRadius.circular(16),
              border: Border.all(color: Colors.white10),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Text(
                      code,
                      style: const TextStyle(color: AppColors.primary, fontWeight: FontWeight.w900, fontSize: 12),
                    ),
                    const Spacer(),
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                      decoration: BoxDecoration(
                        color: statusColor.withOpacity(0.18),
                        borderRadius: BorderRadius.circular(8),
                        border: Border.all(color: statusColor.withOpacity(0.4)),
                      ),
                      child: Text(
                        status.replaceAll('_', ' ').toUpperCase(),
                        style: TextStyle(color: statusColor, fontSize: 10, fontWeight: FontWeight.w900),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 8),
                Text(
                  subject,
                  style: const TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 15),
                ),
                const SizedBox(height: 4),
                Text(
                  desc,
                  style: const TextStyle(color: AppColors.textMuted, fontSize: 13, height: 1.4),
                ),
                if (adminResp.isNotEmpty) ...[
                  const SizedBox(height: 12),
                  Container(
                    width: double.infinity,
                    padding: const EdgeInsets.all(12),
                    decoration: BoxDecoration(
                      color: AppColors.success.withOpacity(0.1),
                      borderRadius: BorderRadius.circular(10),
                      border: Border.all(color: AppColors.success.withOpacity(0.35)),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        const Text(
                          'ADMIN SUPPORT RESPONSE',
                          style: TextStyle(color: AppColors.success, fontSize: 10, fontWeight: FontWeight.w900),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          adminResp,
                          style: const TextStyle(color: AppColors.textLight, fontSize: 12.5, height: 1.35),
                        ),
                      ],
                    ),
                  ),
                ],
                if (created.isNotEmpty) ...[
                  const SizedBox(height: 8),
                  Text(
                    created,
                    style: TextStyle(color: AppColors.textMuted.withOpacity(0.7), fontSize: 11),
                  ),
                ],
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
        const Text('Driver Partner FAQ', style: TextStyle(color: AppColors.textLight, fontSize: 16, fontWeight: FontWeight.bold)),
        const SizedBox(height: 12),
        _buildFAQTile('When do I receive trip payouts?', 'Weekly automatic payouts are transferred every Monday directly to your registered payout method, or instantly via Instant Payout.'),
        _buildFAQTile('How are vehicle categories assigned?', 'Upload your vehicle interior & exterior photos and select your category under Verification Documents. Admin reviews and approves your category so you receive matching ride requests.'),
        _buildFAQTile('Can I accept another nearby trip while driving?', 'Yes! When a nearby trip in your vehicle category comes in while you are completing a trip, you can accept it to queue it as your next trip or decline it without interrupting your current ride.'),
        _buildFAQTile('What if a rider cancels a ride?', 'Rider cancellations reflect immediately on your screen so you can return to accepting new requests right away.'),
        _buildFAQTile('How does live navigation work?', 'Tap the Maps button on any active trip to open turn-by-turn routing in Google Maps.'),
      ],
    );
  }

  Widget _buildFieldLabel(String text) {
    return Text(
      text,
      style: const TextStyle(color: AppColors.textLight, fontSize: 13, fontWeight: FontWeight.w700),
    );
  }

  InputDecoration _inputDecoration(String hint) {
    return InputDecoration(
      hintText: hint,
      hintStyle: const TextStyle(color: Colors.white30, fontSize: 13),
      filled: true,
      fillColor: AppColors.surfaceDark,
      border: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: Colors.white12)),
      enabledBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: Colors.white12)),
      focusedBorder: OutlineInputBorder(borderRadius: BorderRadius.circular(14), borderSide: const BorderSide(color: AppColors.primary)),
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
    );
  }

  Widget _buildDropdown({
    required String value,
    required List<Map<String, String>> items,
    required ValueChanged<String?> onChanged,
  }) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 2),
      decoration: BoxDecoration(
        color: AppColors.surfaceDark,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: Colors.white12),
      ),
      child: DropdownButtonHideUnderline(
        child: DropdownButton<String>(
          value: value,
          isExpanded: true,
          dropdownColor: AppColors.surfaceDark,
          icon: const Icon(Icons.arrow_drop_down_rounded, color: AppColors.primary),
          style: const TextStyle(color: AppColors.textLight, fontSize: 14, fontWeight: FontWeight.w600),
          items: items
              .map((item) => DropdownMenuItem<String>(
                    value: item['value'],
                    child: Text(item['label']!),
                  ))
              .toList(),
          onChanged: onChanged,
        ),
      ),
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
