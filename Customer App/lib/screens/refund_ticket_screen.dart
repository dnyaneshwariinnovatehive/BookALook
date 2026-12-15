import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:flutter_dotenv/flutter_dotenv.dart';
import '../services/http_client.dart' as http;

class CustomerRefundTicketsScreen extends StatefulWidget {
  const CustomerRefundTicketsScreen({super.key});

  @override
  State<CustomerRefundTicketsScreen> createState() =>
      _CustomerRefundTicketsScreenState();
}

class _CustomerRefundTicketsScreenState
    extends State<CustomerRefundTicketsScreen> {
  static const _path = '/customer/refund-tickets';
  int _page = 1;
  late Future<Map<String, dynamic>> _result = _load();

  Future<Map<String, dynamic>> _load() => _request('$_path?page=$_page');

  void _goTo(int page) => setState(() {
    _page = page;
    _result = _load();
  });

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Refund tickets'),
        actions: [
          IconButton(
            onPressed: () => _goTo(_page),
            icon: const Icon(Icons.refresh),
            tooltip: 'Refresh',
          ),
        ],
      ),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _result,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return Center(
              child: TextButton(
                onPressed: () => _goTo(_page),
                child: const Text('Could not load tickets. Retry'),
              ),
            );
          }
          final page = snapshot.data!;
          final tickets = (page['data'] as List).cast<Map<String, dynamic>>();
          return ListView(
            children: [
              if (tickets.isEmpty)
                const ListTile(title: Text('No refund tickets.')),
              for (final ticket in tickets)
                ListTile(
                  title: Text(ticket['salon_name'].toString()),
                  subtitle: Text(
                    '${ticket['appointment_date']} · ${_status(ticket['status'].toString())}',
                  ),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () async {
                    await Navigator.of(context).push(
                      MaterialPageRoute(
                        builder: (_) => RefundTicketScreen(
                          path:
                              "/customer/appointments/${ticket['appointment_id']}/refund-ticket",
                        ),
                      ),
                    );
                    if (mounted) _goTo(_page);
                  },
                ),
              if ((page['last_page'] as int) > 1)
                Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    TextButton(
                      onPressed: _page > 1 ? () => _goTo(_page - 1) : null,
                      child: const Text('Previous'),
                    ),
                    Text('Page $_page of ${page['last_page']}'),
                    TextButton(
                      onPressed: _page < (page['last_page'] as int)
                          ? () => _goTo(_page + 1)
                          : null,
                      child: const Text('Next'),
                    ),
                  ],
                ),
            ],
          );
        },
      ),
    );
  }
}

Future<Map<String, dynamic>> _request(
  String path, [
  Map<String, String>? data,
]) async {
  final prefs = await SharedPreferences.getInstance();
  final token = prefs.getString('auth_token');
  if (token == null || token.isEmpty) throw Exception('Please sign in again.');
  final url = Uri.parse(
    '${dotenv.env['API_BASE_URL'] ?? 'http://127.0.0.1:8000/api'}$path',
  );
  final headers = {
    'Authorization': 'Bearer $token',
    'Accept': 'application/json',
    'Content-Type': 'application/json',
  };
  final response = data == null
      ? await http.get(url, headers: headers)
      : await http.post(url, headers: headers, body: jsonEncode(data));
  final body =
      jsonDecode(utf8.decode(response.bodyBytes)) as Map<String, dynamic>;
  if (response.statusCode >= 400) {
    throw Exception(body['message'] ?? 'Could not load refund ticket.');
  }
  return body;
}

String _status(String value) => switch (value) {
  'open' => 'Open',
  'in_review' => 'In review',
  'escalated' => 'Escalated to BookALook',
  'resolved' => 'Resolved',
  'declined' => 'Declined',
  'closed' => 'Closed',
  _ => value,
};

String _author(String value) => switch (value) {
  'customer' => 'Customer',
  'salon' => 'Salon',
  'superadmin' => 'BookALook support',
  _ => value,
};

/// A conversation about a booking and its recorded payment refunds.
class RefundTicketScreen extends StatefulWidget {
  final String path;
  final bool canCreate;

  const RefundTicketScreen({
    super.key,
    required this.path,
    this.canCreate = false,
  });

  @override
  State<RefundTicketScreen> createState() => _RefundTicketScreenState();
}

class _RefundTicketScreenState extends State<RefundTicketScreen> {
  final _message = TextEditingController();
  late Future<Map<String, dynamic>> _result = _request(widget.path);
  String? _nextStatus;
  bool _sending = false;

  @override
  void dispose() {
    _message.dispose();
    super.dispose();
  }

  void _reload() {
    setState(() {
      _nextStatus = null;
      _result = _request(widget.path);
    });
  }

  Future<void> _send(bool creating) async {
    final message = _message.text.trim();
    if (message.isEmpty || _sending) return;
    setState(() => _sending = true);
    try {
      final result = await _request(
        creating ? widget.path : '${widget.path}/reply',
        {'message': message, if (_nextStatus != null) 'status': _nextStatus!},
      );
      if (!mounted) return;
      _message.clear();
      setState(() {
        _result = Future.value(result);
        _nextStatus = null;
      });
    } catch (error) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(error.toString().replaceFirst('Exception: ', '')),
        ),
      );
    } finally {
      if (mounted) setState(() => _sending = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('Refund ticket'),
        actions: [
          IconButton(
            onPressed: _sending ? null : _reload,
            icon: const Icon(Icons.refresh),
            tooltip: 'Refresh',
          ),
        ],
      ),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _result,
        builder: (context, snapshot) {
          if (snapshot.connectionState != ConnectionState.done) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return Center(
              child: TextButton(
                onPressed: _reload,
                child: const Text('Could not load ticket. Retry'),
              ),
            );
          }

          final ticket = snapshot.data?['ticket'] as Map<String, dynamic>?;
          final status = ticket?['status'] as String?;
          final statuses = (ticket?['allowed_statuses'] as List? ?? const [])
              .cast<String>();
          final messages = (ticket?['messages'] as List? ?? const [])
              .cast<Map<String, dynamic>>();
          final refunds = (ticket?['payment_refunds'] as List? ?? const [])
              .cast<Map<String, dynamic>>();
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              if (ticket == null)
                const Text(
                  'Tell the salon why you’re requesting a refund. You can track replies here.',
                )
              else ...[
                Text(
                  ticket['salon_name'].toString(),
                  style: Theme.of(context).textTheme.titleLarge,
                ),
                Text('Status: ${_status(status!)}'),
                const SizedBox(height: 12),
                Text(
                  'Payment refunds',
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                if (refunds.isEmpty) const Text('No payment refund recorded.'),
                for (final refund in refunds)
                  Text(
                    '₹${refund['amount']} · ${_status(refund['status'].toString())}',
                  ),
                const Divider(height: 32),
                for (final entry in messages)
                  Card(
                    child: ListTile(
                      title: Text(_author(entry['author_role'].toString())),
                      subtitle: Text(
                        '${entry['created_at']} UTC\n'
                        '${entry['body']}'
                        '${entry['status'] == null ? '' : '\nStatus: ${_status(entry['status'].toString())}'}',
                      ),
                    ),
                  ),
              ],
              if ((ticket == null && widget.canCreate) ||
                  (ticket != null && status != 'closed')) ...[
                const SizedBox(height: 16),
                if (statuses.isNotEmpty)
                  DropdownButtonFormField<String>(
                    initialValue: _nextStatus ?? '',
                    decoration: const InputDecoration(
                      labelText: 'Update ticket status',
                    ),
                    items: [
                      const DropdownMenuItem(
                        value: '',
                        child: Text('Reply only'),
                      ),
                      for (final option in statuses)
                        DropdownMenuItem(
                          value: option,
                          child: Text(_status(option)),
                        ),
                    ],
                    onChanged: _sending
                        ? null
                        : (value) {
                            setState(
                              () => _nextStatus = value == '' ? null : value,
                            );
                          },
                  ),
                TextField(
                  controller: _message,
                  enabled: !_sending,
                  minLines: 2,
                  maxLines: 5,
                  maxLength: 2000,
                  onChanged: (_) => setState(() {}),
                  decoration: InputDecoration(
                    labelText: ticket == null
                        ? 'Reason for request'
                        : 'Message',
                  ),
                ),
                FilledButton(
                  onPressed: _sending || _message.text.trim().isEmpty
                      ? null
                      : () => _send(ticket == null),
                  child: Text(
                    _sending
                        ? 'Sending…'
                        : ticket == null
                        ? 'Open refund ticket'
                        : 'Send update',
                  ),
                ),
              ],
            ],
          );
        },
      ),
    );
  }
}
