package ReportWindow;

use strict;
use warnings;
use Fcntl qw(LOCK_SH LOCK_EX LOCK_NB O_CREAT O_EXCL O_RDWR);

# Each worker owns its descriptors. Closing a request or losing the worker releases its lock.
my %pending;

sub admit {
    my ($r) = @_;
    my $scope = $r->variable('arg_report_window') // '';
    return '' unless $r->request_method eq 'POST'
        && $scope =~ /\A[1-9][0-9]{0,18}\.\d{4}-\d{2}-\d{2}\.([0-9]{10})\z/;
    my $cutoff = $1;
    my $received = $r->variable('msec');
    return $received if $received >= $cutoff;

    my $directory = $r->variable('realpath_root') . '/../storage/framework/report-windows';
    open(my $handle, '<', "$directory/$scope") or return '';
    flock($handle, LOCK_SH | LOCK_NB) or return '';
    my $id = $r->variable('request_id');
    my $path = "$directory/$scope.$id.pending";
    sysopen(my $ticket, $path, O_CREAT | O_EXCL | O_RDWR, 0640) or return '';
    unless (flock($ticket, LOCK_EX | LOCK_NB)) {
        unlink $path;
        return '';
    }
    $pending{$id} = [$handle, $ticket, $path];
    return $received;
}

sub finish {
    my ($r) = @_;
    my $request = delete $pending{$r->variable('request_id')};
    unlink $request->[2] if $request;
    return '1';
}

1;
